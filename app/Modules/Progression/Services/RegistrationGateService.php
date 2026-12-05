<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\Course\CoursePrerequisite;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\Invoice;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Models\Result\Grade;
use App\Models\User\Student;
use App\Modules\Fee\Services\FeeGeneratorService;
use App\Modules\Progression\Exceptions\ProgressionException;

/**
 * Session promotion (A47) §10 — the registration gate. Shared by
 * GET /me/registration-context (read) and the existing enrollment write
 * path (enforced). A student with no StudentSessionStanding history at all
 * (this feature never rolled out for them, or they predate it) is treated
 * as unrestricted — the gate only applies once a target standing exists.
 */
class RegistrationGateService
{
    public function __construct(
        private readonly CarryoverService $carryovers,
        private readonly FeeGeneratorService $feeGenerator,
        private readonly \App\Modules\Enrollment\Services\RegistrationFeeService $registrationFee,
    ) {
    }

    /** @return array{can_register: bool, blockers: list<array>} */
    public function gate(Student $student, Semester $semester, ?StudentSessionStanding $standing, PromotionPolicy $policy): array
    {
        $blockers = [];

        if ($standing !== null && ($standing->registration_status === 'DEFERRED')) {
            $blockers[] = ['code' => 'STANDING_NOT_ELIGIBLE', 'message' => 'Your registration for this session is deferred.'];
        }

        if ($policy->block_registration_on_prior_debt) {
            $invoices = $this->outstandingPriorInvoices($student, $semester);
            $hasOverride = $standing?->hasDebtOverride() ?? false;
            if ($invoices->isNotEmpty() && ! $hasOverride) {
                $blockers[] = [
                    'code' => 'OUTSTANDING_DEBT',
                    'message' => 'You have outstanding fees from a previous session.',
                    'invoices' => $invoices->map(fn (Invoice $i) => [
                        'id' => $i->id, 'invoice_number' => $i->invoice_number,
                        'session_name' => $i->session?->name, 'fee_type' => $i->feeType?->name,
                        'balance' => $i->balance(),
                    ])->values()->all(),
                ];
            }
        }

        // 2026-12-05: a registration fee (category REGISTRATION) not yet paid.
        $feeBlocker = $this->registrationFee->blocker($student, $semester);
        if ($feeBlocker !== null) {
            $blockers[] = $feeBlocker;
        }

        return ['can_register' => $blockers === [], 'blockers' => $blockers];
    }

    /** Enforced on the write path. Throws ProgressionException (422) with the matching code. */
    public function assertCanRegister(Student $student, CourseOffering $offering, Semester $semester, ?StudentSessionStanding $standing, PromotionPolicy $policy): void
    {
        if ($standing === null) {
            return; // no progression history for this student/session — unrestricted, per this class's own docblock.
        }

        // The registration fee is enforced by EnrollmentService::enroll() for
        // a student registering themselves; an admin may still enrol them.
        $blockers = array_values(array_filter($this->gate($student, $semester, $standing, $policy)['blockers'], fn (array $b) => $b['code'] !== 'REGISTRATION_FEE_UNPAID'));
        if ($blockers !== []) {
            throw ProgressionException::make($blockers[0]['code'], $blockers[0]['message'], ['blockers' => $blockers]);
        }

        $outstanding = $this->carryovers->outstandingCourses($student, $policy, $semester);
        $carryoverCourseIds = $outstanding->pluck('course.id');
        $registeredUnits = StudentEnrollment::query()
            ->where('student_id', $student->id)->where('semester_id', $semester->id)->where('status', 'ENROLLED')
            ->whereHas('offering')->with('offering.course')->get()
            ->sum(fn (StudentEnrollment $e) => $e->offering->course->credit_units ?? 0);

        if ($registeredUnits + $offering->course->credit_units > $policy->max_credit_units_per_semester) {
            throw ProgressionException::make('CREDIT_LOAD_EXCEEDED', 'This would exceed the maximum credit units allowed this semester.');
        }

        $hasPrereqs = CoursePrerequisite::query()->where('course_id', $offering->course_id)->exists();
        if ($hasPrereqs) {
            $missing = CoursePrerequisite::query()->where('course_id', $offering->course_id)->pluck('prerequisite_id')->reject(
                fn (int $prereqId) => Grade::query()->where('student_id', $student->id)->where('course_id', $prereqId)->where('status', 'PUBLISHED')->where('grade_point', '>', 0)->exists()
            );
            if ($missing->isNotEmpty()) {
                throw ProgressionException::make('PREREQUISITE_NOT_MET', 'A prerequisite for this course has not been passed yet.');
            }
        }
    }

    /** §10 — CARRYOVER_NOT_DROPPABLE guard for the drop path. */
    public function assertDroppable(Student $student, CourseOffering $offering, Semester $semester, PromotionPolicy $policy): void
    {
        $isCarryover = $this->carryovers->outstandingCourses($student, $policy, $semester)->contains(fn (array $row) => $row['course']->id === $offering->course_id);
        if ($isCarryover) {
            throw ProgressionException::make('CARRYOVER_NOT_DROPPABLE', 'A carryover course cannot be dropped.');
        }
    }

    /** Side effects of a successful enrollment: mark the standing REGISTERED on the first one, generate the carryover fee. */
    public function onRegistered(Student $student, CourseOffering $offering, ?StudentSessionStanding $standing, PromotionPolicy $policy): void
    {
        if ($standing === null) {
            return;
        }

        if ($standing->registration_status === 'NOT_REGISTERED') {
            $standing->update(['registration_status' => 'REGISTERED']);
        }

        if ($policy->carryover_fee_type_id !== null) {
            $isCarryover = $this->carryovers->outstandingCourses($student, $policy, $offering->semester)->contains(fn (array $row) => $row['course']->id === $offering->course_id);
            if ($isCarryover) {
                $this->feeGenerator->createInvoiceIfMissing($student->user_id, $policy->carryover_fee_type_id, $offering->academic_session_id);
            }
        }
    }

    private function outstandingPriorInvoices(Student $student, Semester $semester)
    {
        return Invoice::query()
            ->where('student_id', $student->id)
            ->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])
            ->whereHas('session', fn ($q) => $q->where('start_date', '<', $semester->academicSession->start_date))
            ->with(['session', 'feeType'])
            ->get();
    }
}
