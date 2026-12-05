<?php

namespace App\Modules\Enrollment\Services;

use App\Models\Course\ClassSchedule;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\Attendance;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Models\User\Student;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Course\Services\CourseService;
use App\Modules\Enrollment\Exceptions\EnrollmentException;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use App\Modules\Progression\Services\RegistrationGateService;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * enrollment_README.md "Notes for Developers" — eligibility checks (prerequisites,
 * offering status, capacity, registration window) all live here.
 */
class EnrollmentService
{
    public function __construct(
        private readonly CourseService $courses,
        private readonly AuditService $audit,
        private readonly MoodleSyncService $moodleSync,
        private readonly RegistrationGateService $registrationGate,
        private readonly RegistrationFeeService $registrationFee,
    ) {
    }

    public function enroll(int $studentId, int $offeringId, int $semesterId, User $actor): StudentEnrollment
    {
        /** @var Student $student */
        $student = Student::query()->findOrFail($studentId);
        if ($student->status !== 'ACTIVE') {
            throw EnrollmentException::make('STANDING_NOT_ELIGIBLE', 'Student is not ACTIVE.');
        }

        /** @var CourseOffering $offering */
        $offering = CourseOffering::query()->findOrFail($offeringId);

        if (StudentEnrollment::query()->where('student_id', $studentId)->where('offering_id', $offeringId)->exists()) {
            throw EnrollmentException::make('ALREADY_ENROLLED', 'Student is already enrolled in this offering.', Response::HTTP_CONFLICT);
        }

        // B24.2 — a student could enrol in any offering at all, including one belonging to a
        // program (even another major program) they were never admitted into. A course only
        // counts as theirs if it's on their own program's curriculum.
        if (! ProgramCourse::query()->where('program_id', $student->program_id)->where('course_id', $offering->course_id)->exists()) {
            throw EnrollmentException::make('COURSE_OUTSIDE_PROGRAM', 'This course is not part of your programme.', Response::HTTP_FORBIDDEN);
        }

        if ($offering->status !== 'OPEN') {
            throw EnrollmentException::make('OFFERING_NOT_OPEN', 'This offering is not open for enrollment.');
        }

        $semester = $offering->semester;
        $now = now();
        if ($semester->registration_start !== null && $now->lt($semester->registration_start)) {
            throw EnrollmentException::make('REGISTRATION_CLOSED', 'The registration window has not opened yet.');
        }
        if ($semester->registration_end !== null && $now->gt($semester->registration_end)) {
            throw EnrollmentException::make('REGISTRATION_CLOSED', 'The registration window has closed.');
        }

        if ($offering->max_capacity !== null) {
            $enrolledCount = StudentEnrollment::query()->where('offering_id', $offeringId)->where('status', 'ENROLLED')->count();
            if ($enrolledCount >= $offering->max_capacity) {
                throw EnrollmentException::make('OFFERING_FULL', 'This offering is at full capacity.', Response::HTTP_BAD_REQUEST);
            }
        }

        // 2026-12-05: a student registering themselves pays the registration
        // fee first (when one applies); an admin can still enrol them.
        if ((int) $actor->id === (int) $student->user_id) {
            $this->registrationFee->assertPaid($student, $offering);
        }

        if (! $this->courses->hasPassedPrerequisites($studentId, $offering->course_id)) {
            throw EnrollmentException::make('PREREQUISITE_NOT_MET', 'Student has not passed all prerequisites for this course.');
        }

        // A47 §10 — debt gate, standing gate, credit load, prerequisites (duplicated deliberately:
        // ProgressionException carries the contract's error codes the plain abort_unless above doesn't).
        $policy = PromotionPolicy::forMajorProgram((int) $student->program?->major_program_id);
        $standing = StudentSessionStanding::query()->where('student_id', $studentId)->where('academic_session_id', $offering->academic_session_id)->where('state', 'OPEN')->first();
        $this->registrationGate->assertCanRegister($student, $offering, $semester, $standing, $policy);

        $enrollment = StudentEnrollment::query()->create([
            'student_id' => $studentId,
            'offering_id' => $offeringId,
            'semester_id' => $offering->semester_id,
            'status' => 'ENROLLED',
            'enrolled_at' => now(),
        ]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'ENROLL', 'entityType' => 'StudentEnrollment', 'entityId' => $enrollment->id, 'newValues' => $enrollment->only(['student_id', 'offering_id', 'semester_id', 'status', 'enrolled_at'])]);
        Log::info('Student enrolled', ['studentId' => $studentId, 'offeringId' => $offeringId, 'enrollmentId' => $enrollment->id]);

        $this->registrationGate->onRegistered($student, $offering, $standing, $policy);

        try {
            $this->moodleSync->pushEnrollment($enrollment->id, $actor);
        } catch (Throwable $e) {
            // A Moodle-side failure must not roll back the enrollment that triggered it —
            // MoodleSyncService already records FAILED + syncError on its own mapping row;
            // this is the outer safety net for anything else.
            Log::warning('Moodle sync failed on enrollment', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        try {
            $this->moodleSync->syncCohortMembership($enrollment, add: true);
        } catch (Throwable $e) {
            // Same discipline as pushEnrollment() above — a Moodle-side
            // cohort failure must not roll back the enrollment itself.
            Log::warning('Moodle cohort sync failed on enrollment', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        // Backend brief item 8 (2026-09-28): invoices used to depend on the
        // student opening their fees page, which calls this same resolver
        // (POST /fees/invoices/resolve). Registering for a course is one of
        // the events that should raise a missing mandatory invoice on its
        // own, so a student who never visits the fees screen still gets
        // billed. resolveForUser() is idempotent/cheap, per that method's
        // own contract — same discipline as the Moodle calls above.
        try {
            app(\App\Modules\Fee\Services\FeeGeneratorService::class)->resolveForUser($student->user);
        } catch (Throwable $e) {
            Log::warning('Fee resolution failed on enrollment', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        // Exam clearance (two-phase progression): put the new enrollment's
        // student in (or keep them out of) the course's Moodle "Exam cleared"
        // group. No-op unless the exam lock is on; deferred past the response.
        try {
            app(\App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher::class)->afterEnrollment($studentId, $offeringId);
        } catch (Throwable $e) {
            Log::warning('Exam clearance re-sync could not be triggered on enrollment', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        return $enrollment->fresh();
    }

    /**
     * @param array<int, int> $offeringIds
     * @return array{enrolled: array<int, array{id: int, offeringId: int, status: string}>, errors: array<int, array{offeringId: int, code: ?string, message: string}>}
     */
    public function bulkEnroll(int $studentId, array $offeringIds, int $semesterId, User $actor): array
    {
        $enrolled = [];
        $errors = [];

        foreach ($offeringIds as $offeringId) {
            try {
                $enrollment = $this->enroll($studentId, $offeringId, $semesterId, $actor);
                $enrolled[] = ['id' => $enrollment->id, 'offeringId' => $offeringId, 'status' => $enrollment->status];
            } catch (HttpException $e) {
                // B24 — carry the coded exception's error code through when one exists
                // (EnrollmentException/ProgressionException), so a bulk row failure is as
                // diagnosable as a single-enroll one instead of a bare message.
                $code = property_exists($e, 'errorCode') ? $e->errorCode : null;
                $errors[] = ['offeringId' => $offeringId, 'code' => $code, 'message' => $e->getMessage()];
            }
        }

        return ['enrolled' => $enrolled, 'errors' => $errors];
    }

    /**
     * enrollment_workflow.md §3 — within the registration window it's a
     * no-penalty DROPPED; after the window it's a transcript-visible WITHDRAWN.
     */
    public function drop(StudentEnrollment $enrollment, ?string $reason, User $actor): StudentEnrollment
    {
        abort_unless($enrollment->status === 'ENROLLED', Response::HTTP_BAD_REQUEST, 'This enrollment is not active.');

        $semester = $enrollment->offering->semester;

        // A47 §10 — a carryover course cannot be dropped.
        $student = $enrollment->student;
        if ($student !== null) {
            $policy = PromotionPolicy::forMajorProgram((int) $student->program?->major_program_id);
            $this->registrationGate->assertDroppable($student, $enrollment->offering, $semester, $policy);
        }
        $status = $semester->registration_end !== null && now()->gt($semester->registration_end) ? 'WITHDRAWN' : 'DROPPED';

        $old = $enrollment->only(['status', 'dropped_at']);
        $enrollment->update(['status' => $status, 'dropped_at' => now()]);

        $this->audit->log([
            'userId' => $actor->id,
            'action' => 'UPDATE',
            'entityType' => 'StudentEnrollment',
            'entityId' => $enrollment->id,
            'oldValues' => $old,
            'newValues' => ['status' => $status, 'dropped_at' => $enrollment->dropped_at, 'reason' => $reason],
        ]);
        Log::info('Student dropped enrollment', ['enrollmentId' => $enrollment->id, 'status' => $status, 'reason' => $reason]);

        try {
            $this->moodleSync->pushEnrollment($enrollment->id, $actor);
        } catch (Throwable $e) {
            // A Moodle-side failure must not roll back the drop that triggered it —
            // MoodleSyncService already records FAILED + syncError on its own mapping row;
            // this is the outer safety net for anything else.
            Log::warning('Moodle sync failed on enrollment drop', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        try {
            $this->moodleSync->syncCohortMembership($enrollment, add: false);
        } catch (Throwable $e) {
            // Same discipline as pushEnrollment() above.
            Log::warning('Moodle cohort sync failed on enrollment drop', ['enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
        }

        return $enrollment->fresh();
    }

    /**
     * enrollment_workflow.md §4 — attendance may only be recorded for a
     * student actually enrolled in the offering this schedule belongs to.
     */
    public function recordAttendance(array $payload, User $lecturer): Attendance
    {
        $schedule = ClassSchedule::query()->findOrFail($payload['scheduleId']);

        $enrolled = StudentEnrollment::query()
            ->where('student_id', $payload['studentId'])
            ->where('offering_id', $schedule->offering_id)
            ->where('status', 'ENROLLED')
            ->exists();

        abort_unless($enrolled, Response::HTTP_BAD_REQUEST, 'Student is not enrolled in this offering.');

        if (Attendance::query()
            ->where('student_id', $payload['studentId'])
            ->where('schedule_id', $payload['scheduleId'])
            ->whereDate('attendance_date', $payload['attendanceDate'])
            ->exists()
        ) {
            throw new HttpException(Response::HTTP_CONFLICT, 'Attendance for this student/schedule/date already recorded.');
        }

        $attendance = Attendance::query()->create([
            'student_id' => $payload['studentId'],
            'schedule_id' => $payload['scheduleId'],
            'attendance_date' => $payload['attendanceDate'],
            'status' => $payload['status'],
            'remarks' => $payload['remarks'] ?? null,
            'created_at' => now(),
        ]);

        $this->audit->log(['userId' => $lecturer->id, 'action' => 'CREATE', 'entityType' => 'Attendance', 'entityId' => $attendance->id, 'newValues' => $attendance->only(['student_id', 'schedule_id', 'attendance_date', 'status', 'remarks'])]);

        return $attendance;
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array{recorded: int, errors: array<int, array{studentId: int, message: string}>}
     */
    public function recordBulkAttendance(int $scheduleId, string $attendanceDate, array $records, User $lecturer): array
    {
        $recorded = 0;
        $errors = [];

        foreach ($records as $record) {
            try {
                $this->recordAttendance([
                    'studentId' => $record['studentId'],
                    'scheduleId' => $scheduleId,
                    'attendanceDate' => $attendanceDate,
                    'status' => $record['status'],
                    'remarks' => $record['remarks'] ?? null,
                ], $lecturer);
                $recorded++;
            } catch (HttpException $e) {
                $errors[] = ['studentId' => $record['studentId'], 'message' => $e->getMessage()];
            }
        }

        Log::info('Bulk attendance recorded', ['scheduleId' => $scheduleId, 'recorded' => $recorded, 'errors' => count($errors)]);

        return ['recorded' => $recorded, 'errors' => $errors];
    }
}
