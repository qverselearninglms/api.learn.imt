<?php

namespace App\Modules\User\Services;

use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns an applicant who has paid acceptance and tuition (at least half of
 * it) into a student (2026-11-26): the admission is accepted (made from
 * their programme choice if there is none), a student record is created with
 * a new matric number, placed at a level in their admission session, and
 * pushed to Moodle. Used at login and by the old portal reconcile.
 */
class PaidApplicantConverter
{
    public function __construct(
        private readonly StudentCreationService $students,
        private readonly AuditService $audit,
    ) {}

    /** @return array{eligible: bool, reasons: list<string>, acceptance: float, tuition: float, tuitionInvoice: float, entrySessionId: int|null} */
    public function eligibility(int $userId): array
    {
        $paid = DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')->leftJoin('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->where('i.user_id', $userId)->where('p.status', 'COMPLETED')->where('p.is_test_mode', false)
            ->groupBy('f.category')->get(['f.category', DB::raw('SUM(p.amount) as total')])->pluck('total', 'category');
        // 2026-11-26: the invoices count too, as the admission stepper reads
        // them. The old portal migration records a fee the old portal marked
        // paid with no Credo receipt as a PAID invoice with no payment row;
        // counting payments alone kept those people applicants.
        $invoices = DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')->where('i.user_id', $userId)
            ->whereIn('f.category', ['ACCEPTANCE', 'TUITION'])->where('i.status', '!=', 'CANCELLED')
            ->get(['f.category', 'i.amount', 'i.amount_paid', 'i.status']);
        $settled = fn (string $c) => $invoices->where('category', $c)->contains(fn ($i) => $i->status === 'PAID');
        $credited = fn (string $c) => (float) $invoices->where('category', $c)->sum(fn ($i) => (float) $i->amount_paid);
        $acceptance = max((float) ($paid['ACCEPTANCE'] ?? 0), $credited('ACCEPTANCE'));
        $tuition = max((float) ($paid['TUITION'] ?? 0), $credited('TUITION'));
        $invoice = (float) $invoices->where('category', 'TUITION')->max(fn ($i) => (float) $i->amount);
        $acceptanceSettled = $settled('ACCEPTANCE');
        $tuitionSettled = $settled('TUITION');
        $admission = DB::table('admissions as a')->join('admission_applications as ap', 'ap.id', '=', 'a.application_id')
            ->where('ap.user_id', $userId)->orderByDesc('a.id')->first(['a.status', 'a.session_id', 'ap.status as application_status']);
        $choice = DB::table('admission_program_choices')->where('user_id', $userId)->orderByDesc('id')->first(['session_id']);

        $reasons = [];
        if (Student::query()->where('user_id', $userId)->exists()) {
            $reasons[] = 'Already a student.';
        }
        if ($acceptance <= 0 && ! $acceptanceSettled) {
            $reasons[] = 'Acceptance fee not paid.';
        }
        if (! $tuitionSettled && ($tuition <= 0 || ($invoice > 0 && $tuition + 0.01 < $invoice * 0.5))) {
            $reasons[] = 'Less than half of the tuition paid.';
        }
        if ($admission === null && $choice === null) {
            $reasons[] = 'No programme chosen.';
        }
        if ($admission !== null && in_array($admission->status, ['DECLINED', 'EXPIRED'], true)) {
            $reasons[] = "Admission offer {$admission->status}.";
        }
        if ($admission?->application_status === 'REJECTED') {
            $reasons[] = 'Application rejected.';
        }

        return ['eligible' => $reasons === [], 'reasons' => $reasons, 'acceptance' => $acceptance, 'tuition' => $tuition, 'tuitionInvoice' => $invoice,
            'entrySessionId' => isset($admission->session_id) ? (int) $admission->session_id : (isset($choice->session_id) ? (int) $choice->session_id : null)];
    }

    /** At login: a paying applicant becomes a student on the spot. Never throws. */
    public function convertIfEligible(User $user): ?Student
    {
        try {
            $roles = $user->roles()->pluck('name')->map(fn ($r) => Str::lower($r));
            if (! $roles->contains('applicant')) {
                return null;
            }
            $existing = Student::query()->where('user_id', $user->id)->first();
            if ($existing !== null) {
                // Already a student but still holding only the applicant role:
                // give them the student role, as creating the record does.
                return $roles->contains('student') ? null : $this->giveStudentRole($user, $existing);
            }
            $e = $this->eligibility($user->id);
            if (! $e['eligible']) {
                return null;
            }

            return $this->convert($user->id, null, $e['entrySessionId'], null, $user, 'LOGIN', ['Paid acceptance and tuition; converted at login.']);
        } catch (Throwable $e) {
            Log::warning('Login conversion to student failed', ['userId' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function giveStudentRole(User $user, Student $student): Student
    {
        $studentRoleId = Role::query()->where('name', 'student')->value('id');
        if ($studentRoleId === null) {
            return $student;
        }
        DB::transaction(function () use ($user, $student, $studentRoleId) {
            UserRole::query()->firstOrCreate(['user_id' => $user->id, 'role_id' => $studentRoleId]);
            $applicantRoleId = Role::query()->where('name', 'applicant')->value('id');
            if ($applicantRoleId !== null) {
                UserRole::query()->where('user_id', $user->id)->where('role_id', $applicantRoleId)->delete();
            }
            $this->audit->log(['userId' => $user->id, 'action' => 'GRANT_STUDENT_ROLE', 'entityType' => 'Student', 'entityId' => $student->id,
                'newValues' => ['source' => 'LOGIN', 'reason' => 'Had a student record but only the applicant role.']]);
        });

        return $student;
    }

    /** @param  list<string>  $reasons */
    public function convert(int $userId, ?int $levelNumber, ?int $entrySessionId, ?string $oldReg, User $actor, string $source, array $reasons = []): Student
    {
        $student = DB::transaction(function () use ($userId, $levelNumber, $entrySessionId, $oldReg, $actor, $source, $reasons) {
            abort_if(Student::query()->where('user_id', $userId)->exists(), 409, 'Already a student.');
            $admission = Admission::query()->whereHas('application', fn ($q) => $q->where('user_id', $userId))->latest('id')->first();
            if ($admission !== null && $admission->status !== 'ACCEPTED') {
                $admission->update(['status' => 'ACCEPTED']);
            }
            $student = $admission !== null
                ? $this->students->createFromAdmission($userId)
                : $this->students->createFromProgramChoice($userId, AdmissionProgramChoice::query()->where('user_id', $userId)->latest('id')->first());

            $update = ['updated_at' => now()];
            // No level given (login conversion): the entry level rule (2026-11-28), e.g. 200 for direct entry.
            $levelId = $levelNumber !== null
                ? DB::table('levels')->where('numeric_value', $levelNumber)->value('id')
                : app(\App\Modules\Admission\Services\EntryLevelResolver::class)->forChoice(AdmissionProgramChoice::query()->where('user_id', $userId)->latest('id')->first());
            abort_if($levelId === null && $levelNumber !== null, 422, "There is no $levelNumber level.");
            if ($levelId !== null) {
                $update['current_level_id'] = $levelId;
                $update['entry_level_id'] = $levelId;
            }
            if ($entrySessionId !== null) {
                $update['entry_session_id'] = $entrySessionId;
            }
            if ($oldReg !== null && trim($oldReg) !== '') {
                $update['old_reg_number'] = trim($oldReg);
            }
            DB::table('students')->where('id', $student->id)->update($update);

            $this->audit->log(['userId' => $actor->id, 'action' => 'CONVERT_TO_STUDENT', 'entityType' => 'Student', 'entityId' => $student->id,
                'newValues' => ['source' => $source, 'userId' => $userId, 'matricNumber' => $student->matric_number, 'oldRegNumber' => $oldReg,
                    'levelNumber' => $levelNumber ?? DB::table('levels')->where('id', $levelId)->value('numeric_value'), 'entrySessionId' => $entrySessionId, 'reasons' => $reasons]]);

            return $student;
        });

        // Straight to Moodle, like any new student (their courses follow when they register).
        try {
            app(MoodleSyncService::class)->pushUser($userId, $actor);
        } catch (Throwable $e) {
            Log::warning('Converted student not pushed to Moodle yet', ['userId' => $userId, 'error' => $e->getMessage()]);
        }

        return $student->fresh();
    }
}
