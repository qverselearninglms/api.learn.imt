<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\FeeGenerationJob;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * fee_workflow.md — the single idempotent invoice generator every call site
 * (bulk activation job, Admission's application/acceptance-fee triggers, and
 * the on-demand /fees/invoices/resolve endpoint) goes through. Idempotency is
 * enforced by the DB's (user_id, fee_type_id, session_id) unique constraint;
 * a violation here means "already exists," never an error.
 */
class FeeGeneratorService
{
    public function createInvoiceIfMissing(int $userId, int $feeTypeId, ?int $sessionId, ?int $issuedBy = null, ?string $dueDate = null): Invoice
    {
        /** @var FeeType $feeType */
        $feeType = FeeType::query()->findOrFail($feeTypeId);

        $existing = Invoice::query()
            ->where('user_id', $userId)
            ->where('fee_type_id', $feeTypeId)
            ->where('session_id', $sessionId)
            ->first();

        if ($existing !== null) {
            $existing->wasRecentlyCreated = false;

            return $existing;
        }

        try {
            $invoice = Invoice::query()->create([
                'user_id' => $userId,
                'student_id' => optional(Student::query()->where('user_id', $userId)->first())->id,
                'session_id' => $sessionId,
                'invoice_number' => $this->generateInvoiceNumber(),
                'fee_type_id' => $feeType->id,
                'amount' => $feeType->amount,
                'due_date' => $dueDate ?? optional($feeType->default_due_date)?->toDateString() ?? now()->addDays(14)->toDateString(),
                'status' => 'PENDING',
                'issued_by' => $issuedBy,
            ]);
            $invoice->wasRecentlyCreated = true;

            return $invoice;
        } catch (Throwable $e) {
            // Unique-constraint race (two concurrent callers resolving the same
            // user/feeType/session) — the row now exists, fetch and return it.
            $existing = Invoice::query()
                ->where('user_id', $userId)
                ->where('fee_type_id', $feeTypeId)
                ->where('session_id', $sessionId)
                ->first();

            if ($existing !== null) {
                $existing->wasRecentlyCreated = false;

                return $existing;
            }

            throw $e;
        }
    }

    /**
     * fee_workflow.md §4 — On-Demand Resolution Flow. A Student can only be
     * matched against session/program/level-scoped fee types once they have
     * an active Student record; pre-Student users only ever match unscoped
     * fee types (application/acceptance-style).
     *
     * @return array{created: int, invoices: \Illuminate\Support\Collection<int, Invoice>}
     */
    public function resolveForUser(User $user): array
    {
        $student = Student::query()->where('user_id', $user->id)->first();

        $query = FeeType::query()->where('is_active', true);

        // This user's own session (2026-10-29) — sessions run per major
        // program, so "the first active session" billed a Part-Time
        // applicant against Full-Time's session-scoped fees, or missed theirs.
        $activeSessionId = app(\App\Modules\Academic\Services\ActiveTermResolver::class)->sessionForUser($user)?->id;
        $query->where(function (Builder $q) use ($activeSessionId) {
            $q->whereNull('session_id');

            if ($activeSessionId !== null) {
                $q->orWhere('session_id', $activeSessionId);
            }
        });

        if ($student !== null) {
            $query->where(fn(Builder $q) => $q->whereNull('program_id')->orWhere('program_id', $student->program_id))
                ->where(fn(Builder $q) => $q->whereNull('level_id')->orWhere('level_id', $student->current_level_id)
                    // Direct entry (2026-11-28): a new student pays the new-student fees of the programme's entry level (100).
                    ->orWhere(fn (Builder $n) => $n->where('student_type', 'NEW')->where('level_id', $this->newStudentFeeLevelId($student))))
                ->where(fn(Builder $q) => $q->where('student_type', 'ALL')->orWhere('student_type', $this->studentTypeFor($student)));
        } else {
            $query->whereNull('program_id')->whereNull('level_id');
        }

        $created = 0;

        foreach ($query->get() as $feeType) {
            // issued_by is required (2026-10-29: this always threw, so self-service
            // resolution never created an invoice); a self-resolved invoice is
            // issued on the user's own request.
            $invoice = $this->createInvoiceIfMissing($user->id, $feeType->id, $feeType->session_id, $user->id);

            if ($invoice->wasRecentlyCreated) {
                $created++;
            }
        }

        return [
            'created' => $created,
            'invoices' => Invoice::query()->where('user_id', $user->id)->orderByDesc('id')->get(),
        ];
    }

    /**
     * fee_workflow.md §2 — Bulk Invoice Generation Flow, run synchronously
     * (this environment has no queue worker, QUEUE_CONNECTION=sync — same
     * documented deviation the Notification module already carries). Continues
     * past per-student failures rather than aborting the whole batch.
     */
    public function runBulkGeneration(FeeType $feeType, FeeGenerationJob $job): void
    {
        $job->update(['status' => 'RUNNING']);

        $students = $this->eligibleStudentsQuery($feeType)->get();
        $job->update(['eligible_count' => $students->count()]);

        $created = 0;
        $skipped = 0;
        $processed = 0;

        foreach ($students as $student) {
            $processed++;

            try {
                $invoice = $this->createInvoiceIfMissing($student->user_id, $feeType->id, $feeType->session_id, null);

                if ($invoice->wasRecentlyCreated) {
                    $created++;
                } else {
                    $skipped++;
                }
            } catch (Throwable $e) {
                Log::warning('Bulk fee invoice generation failed for one student', [
                    'feeTypeId' => $feeType->id,
                    'studentId' => $student->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $job->update(['processed_count' => $processed, 'created_count' => $created, 'skipped_count' => $skipped]);
        }

        $job->update(['status' => 'DONE']);
    }

    public function eligibleStudentCount(FeeType $feeType): int
    {
        return $this->eligibleStudentsQuery($feeType)->count();
    }

    private function eligibleStudentsQuery(FeeType $feeType): Builder
    {
        $query = Student::query()
            ->where('status', 'ACTIVE')
            ->when($feeType->session_id !== null, fn (Builder $q) => $q->whereHas('admission', fn (Builder $admission) => $admission->where('session_id', $feeType->session_id)))
            ->when($feeType->program_id !== null, fn(Builder $q) => $q->where('program_id', $feeType->program_id))
            ->when($feeType->level_id !== null, fn(Builder $q) => $feeType->student_type === 'NEW'
                // Direct entry (2026-11-28): new students at a higher level pay their entry level's new-student fees.
                ? $q->where(fn (Builder $w) => $w->where('current_level_id', $feeType->level_id)
                    ->orWhere(fn (Builder $de) => $de->where('entry_mode', '!=', 'UTME')
                        ->whereHas('program', fn (Builder $p) => $p->whereRaw('coalesce(programs.entry_level_id, ?) = ?', [$this->levelIdFor(100) ?? 0, $feeType->level_id]))))
                : $q->where('current_level_id', $feeType->level_id));

        if ($feeType->student_type !== 'ALL') {
            $target = $feeType->student_type;
            // Admitted into a session that is active now (any major
            // program's own — a student is only ever admitted into theirs).
            $activeSessionIds = app(\App\Modules\Academic\Services\ActiveTermResolver::class)->activeSessionIds();

            $query->whereHas('admission', function (Builder $q) use ($target, $activeSessionIds) {
                $target === 'NEW'
                    ? $q->whereIn('session_id', $activeSessionIds)
                    : $q->whereNotIn('session_id', $activeSessionIds);
            });
        }

        return $query;
    }

    /**
     * NEW/RETURNING isn't a stored Student attribute — approximated by comparing
     * the student's admission session against the currently-active AcademicSession
     * (a student admitted into the active session reads as NEW, otherwise RETURNING).
     * Documented approximation, not a literal schema field.
     */
    /** The level whose new-student fees a new student pays: the programme's UTME entry level (100). */
    private function newStudentFeeLevelId(Student $student): ?int
    {
        return app(\App\Modules\Admission\Services\EntryLevelResolver::class)->baseLevelId($student->program);
    }

    private function levelIdFor(int $numeric): ?int
    {
        $id = \Illuminate\Support\Facades\DB::table('levels')->where('numeric_value', $numeric)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function studentTypeFor(Student $student): string
    {
        $admissionSessionId = optional($student->admission)?->session_id;

        return $admissionSessionId !== null && in_array($admissionSessionId, app(\App\Modules\Academic\Services\ActiveTermResolver::class)->activeSessionIds(), true) ? 'NEW' : 'RETURNING';
    }

    private function generateInvoiceNumber(): string
    {
        $prefix = 'INV-' . now()->year . '-';

        $last = Invoice::query()
            ->where('invoice_number', 'like', $prefix . '%')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');

        $nextSeq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $nextSeq, 5, '0', STR_PAD_LEFT);
    }
}
