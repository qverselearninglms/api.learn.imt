<?php

namespace App\Modules\Course\Services;

use App\Models\Course\ClassSchedule;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Course\CoursePrerequisite;
use App\Models\Course\ProgramCourse;
use App\Models\Result\Grade;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * course_workflow.md. Program-course assignment, prerequisite checks, offering
 * lifecycle, lecturer assignment, and schedule conflict detection.
 */
class CourseService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function assignToProgram(int $programId, int $courseId, bool $isRequired, User $admin): ProgramCourse
    {
        if (ProgramCourse::query()->where('program_id', $programId)->where('course_id', $courseId)->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'This course is already assigned to this program.');
        }

        $mapping = ProgramCourse::query()->create([
            'program_id' => $programId,
            'course_id' => $courseId,
            'is_required' => $isRequired,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'ProgramCourse', 'entityId' => $mapping->id, 'newValues' => ['programId' => $programId, 'courseId' => $courseId, 'isRequired' => $isRequired]]);

        // Curriculum offerings (2026-11-25): offered to this program in every session that hasn't ended.
        if (($course = Course::query()->find($courseId)) !== null) {
            app(CurriculumOfferingService::class)->generateForCourse($course);
        }

        return $mapping;
    }

    public function addPrerequisite(int $courseId, int $prerequisiteId, User $admin): CoursePrerequisite
    {
        abort_if($courseId === $prerequisiteId, Response::HTTP_BAD_REQUEST, 'A course cannot be a prerequisite of itself.');

        if (CoursePrerequisite::query()->where('course_id', $courseId)->where('prerequisite_id', $prerequisiteId)->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'This prerequisite is already set.');
        }

        $prerequisite = CoursePrerequisite::query()->create([
            'course_id' => $courseId,
            'prerequisite_id' => $prerequisiteId,
            'created_at' => now(),
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'CoursePrerequisite', 'entityId' => $prerequisite->id, 'newValues' => ['courseId' => $courseId, 'prerequisiteId' => $prerequisiteId]]);

        return $prerequisite;
    }

    /**
     * course_workflow.md §3 — called by the Enrollment module before allowing enrollment.
     */
    public function hasPassedPrerequisites(int $studentId, int $courseId): bool
    {
        $prerequisiteIds = CoursePrerequisite::query()->where('course_id', $courseId)->pluck('prerequisite_id');

        if ($prerequisiteIds->isEmpty()) {
            return true;
        }

        foreach ($prerequisiteIds as $prerequisiteId) {
            $passed = Grade::query()
                ->where('student_id', $studentId)
                ->where('course_id', $prerequisiteId)
                ->where('status', 'PUBLISHED')
                ->where('grade_point', '>', 0)
                ->exists();

            if (! $passed) {
                return false;
            }
        }

        return true;
    }

    public function createOffering(array $payload, User $admin): CourseOffering
    {
        // B25/brief item 9 — semesterId is omitted for a SESSION-structured
        // major program (Certificate/Foundational-style); resolve the one
        // auto-managed semester for that session instead of requiring the
        // admin to pick one that doesn't conceptually exist for them.
        $semesterId = $payload['semesterId'] ?? null;
        if ($semesterId === null) {
            $session = \App\Models\Academic\AcademicSession::query()->findOrFail($payload['academicSessionId']);
            $semesterId = app(\App\Modules\Academic\Services\SessionSemesterResolver::class)->forSession($session)->id;
        }

        if (CourseOffering::query()->where('course_id', $payload['courseId'])->where('semester_id', $semesterId)->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'This course is already offered in this semester.');
        }

        $offering = CourseOffering::query()->create([
            'course_id' => $payload['courseId'],
            'academic_session_id' => $payload['academicSessionId'],
            'semester_id' => $semesterId,
            'max_capacity' => $payload['maxCapacity'] ?? null,
            'status' => $payload['status'] ?? 'PLANNED',
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'CourseOffering', 'entityId' => $offering->id, 'newValues' => [
            'courseId' => $offering->course_id,
            'academicSessionId' => $offering->academic_session_id,
            'semesterId' => $offering->semester_id,
            'maxCapacity' => $offering->max_capacity,
            'status' => $offering->status,
        ]]);
        Log::info('Course offering created', ['offeringId' => $offering->id, 'courseId' => $payload['courseId'], 'adminId' => $admin->id]);

        return $offering;
    }

    public function assignLecturer(CourseOffering $offering, int $lecturerId, string $role, User $admin): CourseOfferingLecturer
    {
        if (CourseOfferingLecturer::query()->where('offering_id', $offering->id)->where('lecturer_id', $lecturerId)->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'This lecturer is already assigned to this offering.');
        }

        $assignment = CourseOfferingLecturer::query()->create([
            'offering_id' => $offering->id,
            'lecturer_id' => $lecturerId,
            'role' => $role,
            'created_at' => now(),
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'CourseOfferingLecturer', 'entityId' => $assignment->id, 'newValues' => ['offeringId' => $offering->id, 'lecturerId' => $lecturerId, 'role' => $role]]);

        // Direct request, 2026-09-23: a tutor should "see the courses
        // they have created" on Moodle, as Teacher (editingteacher) —
        // see MoodleSyncService::pushLecturerAssignment()'s own docblock
        // for the full reasoning. Deferred via dispatch(...)->afterResponse()
        // (sandbox/tutor-moodle-sync/README.md §4's explicit "not
        // literally synchronous... the portal action itself always
        // succeeds immediately regardless of Moodle's availability" —
        // same QUEUE_CONNECTION=sync deferral pattern as
        // MoodleReconcileService/EnrollmentDriftService already use, see
        // UserModuleService::createLecturer()'s matching comment).
        // MoodleSyncService resolved lazily inside the closure — this
        // service has no existing dependency on it. Declared `static`
        // — see UserModuleService::createLecturer()'s 2026-09-24
        // comment for why: a plain `function ()` here would otherwise
        // implicitly bind $this (this CourseService instance) into the
        // deferred job regardless of whether the body references it.
        $assignmentId = $assignment->id;
        $adminId = $admin->id;
        dispatch(static function () use ($assignmentId, $adminId) {
            try {
                $syncAdmin = User::query()->find($adminId);
                if ($syncAdmin === null) {
                    return;
                }
                app(MoodleSyncService::class)->pushLecturerAssignment($assignmentId, $syncAdmin);
            } catch (Throwable $e) {
                Log::warning('Moodle lecturer-assignment push failed', ['offeringLecturerId' => $assignmentId, 'error' => $e->getMessage()]);
            }
        })->afterResponse();

        return $assignment;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createSchedule(CourseOffering $offering, array $payload, User $admin): ClassSchedule
    {
        $this->assertNoScheduleConflict($offering, $payload['dayOfWeek'], $payload['startTime'], $payload['endTime'], $payload['venue'], $payload['lecturerId']);

        $schedule = ClassSchedule::query()->create([
            'offering_id' => $offering->id,
            'lecturer_id' => $payload['lecturerId'],
            'day_of_week' => $payload['dayOfWeek'],
            'start_time' => $payload['startTime'],
            'end_time' => $payload['endTime'],
            'venue' => $payload['venue'],
            'class_type' => $payload['classType'],
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'ClassSchedule', 'entityId' => $schedule->id, 'newValues' => $payload]);

        return $schedule;
    }

    public function updateSchedule(ClassSchedule $schedule, array $payload, User $admin): ClassSchedule
    {
        $dayOfWeek = $payload['dayOfWeek'] ?? $schedule->day_of_week;
        $startTime = $payload['startTime'] ?? $schedule->start_time;
        $endTime = $payload['endTime'] ?? $schedule->end_time;
        $venue = $payload['venue'] ?? $schedule->venue;
        $lecturerId = $payload['lecturerId'] ?? $schedule->lecturer_id;

        $this->assertNoScheduleConflict($schedule->offering, $dayOfWeek, $startTime, $endTime, $venue, $lecturerId, $schedule->id);

        $old = $schedule->only(['lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type']);

        $schedule->update(array_filter([
            'lecturer_id' => $payload['lecturerId'] ?? null,
            'day_of_week' => $payload['dayOfWeek'] ?? null,
            'start_time' => $payload['startTime'] ?? null,
            'end_time' => $payload['endTime'] ?? null,
            'venue' => $payload['venue'] ?? null,
            'class_type' => $payload['classType'] ?? null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'ClassSchedule', 'entityId' => $schedule->id, 'oldValues' => $old, 'newValues' => $schedule->fresh()->only(['lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type'])]);

        return $schedule->fresh();
    }

    /**
     * course_workflow.md §4 — venue conflict (same day/venue/semester, overlapping
     * time) and lecturer conflict (same lecturer, overlapping time, any venue).
     */
    private function assertNoScheduleConflict(
        CourseOffering $offering,
        string $dayOfWeek,
        string $startTime,
        string $endTime,
        string $venue,
        int $lecturerId,
        ?int $excludeId = null,
    ): void {
        $overlaps = static fn ($query) => $query
            ->where('day_of_week', $dayOfWeek)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId));

        $venueConflict = $overlaps(
            ClassSchedule::query()
                ->where('venue', $venue)
                ->whereHas('offering', fn ($q) => $q->where('semester_id', $offering->semester_id))
        )->exists();

        abort_if($venueConflict, Response::HTTP_CONFLICT, 'This venue is already booked for an overlapping time slot.');

        $lecturerConflict = $overlaps(ClassSchedule::query()->where('lecturer_id', $lecturerId))->exists();

        abort_if($lecturerConflict, Response::HTTP_CONFLICT, 'This lecturer already has an overlapping class at this time.');
    }
}
