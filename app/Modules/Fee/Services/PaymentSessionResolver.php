<?php

namespace App\Modules\Fee\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Payment\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The academic session a payment belongs to (2026-11-25):
 *  - an applicant's (no student record yet when they paid) application,
 *    acceptance and tuition fees: the session they are admitted into
 *    (ADMISSION);
 *  - any other payment made now (within LIVE_DAYS): the active session in
 *    the payer's scope (ACTIVE);
 *  - an older payment (backfills, the Credo audit): the session whose
 *    dates contain the payment date, within the payer's major program
 * (their own sessions plus institution-wide ones). When no session contains
 * the date, the invoice's session; otherwise none. An admin may set it by
 * hand (source ADMIN), which is then never recalculated.
 *
 * Stored on payments.session_id / session_source (ADMISSION, ACTIVE, PAYMENT_DATE, INVOICE or
 * ADMIN) by Payment's saving hook, and filled once for older payments.
 */
class PaymentSessionResolver
{
    /** @var array<string, list<object>> sessions per major-program scope, for this request */
    private array $sessions = [];

    /** Fees an applicant pays for the session they are admitted into (2026-11-25). */
    public const ADMISSION_FEES = ['APPLICATION', 'ACCEPTANCE', 'TUITION'];

    /**
     * A payment dated within this many days is being made now, so it goes to
     * the active session. Older ones fall back to the session their date is
     * in: which session was active back then isn't recorded.
     */
    public const LIVE_DAYS = 3;

    /** @return array{0: int|null, 1: 'ADMISSION'|'ACTIVE'|'PAYMENT_DATE'|'INVOICE'|null} */
    public function resolve(Payment $payment): array
    {
        $date = $payment->paid_at ?? $payment->created_at ?? now();
        $invoice = $payment->invoice_id !== null
            ? DB::table('invoices')->where('id', $payment->invoice_id)->first(['id', 'session_id', 'student_id', 'fee_type_id', 'user_id'])
            : null;

        $when = Carbon::parse($date);
        $mp = $this->majorProgramOf($invoice);

        // Only applicants (no student record yet when they paid): their
        // application, acceptance and tuition fees belong to the session they
        // are admitted into; an application fee paid in October is for the
        // January session.
        $category = $invoice !== null ? DB::table('fee_types')->where('id', $invoice->fee_type_id)->value('category') : null;
        if ($invoice !== null && in_array($category, self::ADMISSION_FEES, true) && $this->wasApplicantAt((int) $invoice->user_id, $when)) {
            $admission = $this->admissionSessionOf((int) $invoice->user_id, $mp);
            if ($admission !== null) {
                return [(int) $admission->id, 'ADMISSION'];
            }
        }

        // Everyone else paying now pays into the active session.
        if ($when->gte(now()->subDays(self::LIVE_DAYS)->startOfDay())) {
            $active = $this->activeSession($mp);
            if ($active !== null) {
                return [$active, 'ACTIVE'];
            }
        }

        $session = $this->forDate($when, $mp);
        if ($session !== null) {
            return [$session, 'PAYMENT_DATE'];
        }
        if ($invoice?->session_id !== null) {
            return [(int) $invoice->session_id, 'INVOICE'];
        }
        // 2026-11-26: paid before any session covers the date (e.g. before the
        // programme's first session began): the next session to start.
        $next = $this->nextAfter($when, $mp);
        if ($next !== null) {
            return [$next, 'PAYMENT_DATE'];
        }

        return [null, null];
    }

    /** The session whose dates contain $date, for $majorProgramId's scope (null = any, institution-wide first). */
    public function forDate(Carbon $date, ?int $majorProgramId): ?int
    {
        $matches = array_values(array_filter($this->sessionsFor($majorProgramId), fn ($s) => $date->between(Carbon::parse($s->start_date)->startOfDay(), Carbon::parse($s->end_date)->endOfDay())));

        return $this->pick($matches, $majorProgramId);
    }

    /** The first session to start after $date, for $majorProgramId's scope. */
    public function nextAfter(Carbon $date, ?int $majorProgramId): ?int
    {
        $later = array_values(array_filter($this->sessionsFor($majorProgramId), fn ($s) => Carbon::parse($s->start_date)->startOfDay()->gt($date)));
        if ($later === []) {
            return null;
        }
        $first = min(array_map(fn ($s) => Carbon::parse($s->start_date)->toDateString(), $later));

        return $this->pick(array_values(array_filter($later, fn ($s) => Carbon::parse($s->start_date)->toDateString() === $first)), $majorProgramId);
    }

    /** @return list<object> */
    private function sessionsFor(?int $majorProgramId): array
    {
        $key = (string) $majorProgramId;

        return $this->sessions[$key] ??= AcademicSession::query()
            ->when($majorProgramId !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id')))
            ->whereNotNull('start_date')->whereNotNull('end_date')
            ->get(['id', 'start_date', 'end_date', 'major_program_id'])->all();
    }

    /** @param list<object> $matches */
    private function pick(array $matches, ?int $majorProgramId): ?int
    {
        if ($matches === []) {
            return null;
        }
        if (count($matches) === 1) {
            return (int) $matches[0]->id;
        }
        // Several (only possible across major programs when the payer's is unknown):
        // the program's own, then institution-wide; still several = can't tell.
        $own = array_values(array_filter($matches, fn ($s) => $majorProgramId !== null && (int) $s->major_program_id === $majorProgramId));
        if (count($own) === 1) {
            return (int) $own[0]->id;
        }
        $shared = array_values(array_filter($matches, fn ($s) => $s->major_program_id === null));

        return count($shared) === 1 ? (int) $shared[0]->id : null;
    }

    /** The active session for $majorProgramId's scope: its own, else the institution-wide one. */
    public function activeSession(?int $majorProgramId): ?int
    {
        $active = DB::table('academic_sessions')->where('is_active', true)
            ->when($majorProgramId !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id')))
            ->get(['id', 'major_program_id']);
        if ($active->count() === 1) {
            return (int) $active->first()->id;
        }
        $own = $active->filter(fn ($s) => $majorProgramId !== null && (int) $s->major_program_id === $majorProgramId);
        if ($own->count() === 1) {
            return (int) $own->first()->id;
        }
        $shared = $active->whereNull('major_program_id');

        return $shared->count() === 1 ? (int) $shared->first()->id : null;
    }

    /** Whether the person had no student record yet on $date (an applicant then). */
    public function wasApplicantAt(int $userId, Carbon $date): bool
    {
        $created = DB::table('students')->where('user_id', $userId)->value('created_at');

        return $created === null || Carbon::parse($created)->gt($date);
    }

    /**
     * The session a person was (or is being) admitted into: a student's
     * admission session (ActiveTermResolver: an admin's correction, the
     * linked admission, or the admission made from their application);
     * else their latest admission, application or program choice; else the
     * open admission cycle's session (only one open for their scope).
     */
    public function admissionSessionOf(int $userId, ?int $majorProgramId): ?object
    {
        $sessionId = null;
        $student = \App\Models\User\Student::query()->where('user_id', $userId)->first();
        if ($student !== null) {
            $sessionId = app(\App\Modules\Academic\Services\ActiveTermResolver::class)->entrySessionSource($student)['sessionId'];
        }
        $sessionId ??= DB::table('admissions as a')->join('admission_applications as ap', 'ap.id', '=', 'a.application_id')
            ->where('ap.user_id', $userId)->orderByDesc('a.id')->value('a.session_id');
        $sessionId ??= DB::table('admission_applications')->where('user_id', $userId)->orderByDesc('id')->value('session_id');
        $sessionId ??= DB::table('admission_program_choices')->where('user_id', $userId)->orderByDesc('id')->value('session_id');
        if ($sessionId === null && $student === null) {
            $open = DB::table('admission_cycles as c')->join('academic_sessions as s', 's.id', '=', 'c.session_id')->where('c.status', 'OPEN')
                ->when($majorProgramId !== null, fn ($q) => $q->where(fn ($w) => $w->where('s.major_program_id', $majorProgramId)->orWhereNull('s.major_program_id')))
                ->distinct()->pluck('c.session_id');
            $sessionId = $open->count() === 1 ? $open->first() : null;
        }

        return $sessionId !== null ? DB::table('academic_sessions')->where('id', $sessionId)->first(['id', 'name', 'start_date', 'end_date']) : null;
    }

    public function forget(): void
    {
        $this->sessions = [];
    }

    /** The payer's major program: the student's program's, else the fee type's, else their program choice's. */
    private function majorProgramOf(?object $invoice): ?int
    {
        if ($invoice === null) {
            return null;
        }
        $mp = null;
        if ($invoice->student_id !== null) {
            $mp = DB::table('students')->join('programs', 'programs.id', '=', 'students.program_id')->where('students.id', $invoice->student_id)->value('programs.major_program_id');
        }
        $mp ??= DB::table('students')->join('programs', 'programs.id', '=', 'students.program_id')->where('students.user_id', $invoice->user_id)->value('programs.major_program_id');
        $mp ??= DB::table('fee_types')->where('id', $invoice->fee_type_id)->value('major_program_id');

        return $mp !== null ? (int) $mp : null;
    }
}
