<?php

namespace App\Modules\Timetable\Services;

use App\Models\Academic\Semester;
use App\Models\Course\ClassSchedule;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Modules\Academic\Services\AcademicService;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * timetable_README.md §1-3. Class schedule CRUD (a second, calendar-oriented
 * surface over ClassSchedule alongside Course's own nested
 * offerings/:id/schedules endpoints — each module's spec table is
 * implemented as its own thing, not deduplicated across modules) plus
 * role-aware "my timetable" and venue-availability lookups.
 */
class TimetableService
{
    public function __construct(
        private readonly AcademicService $academic,
        private readonly AuditService $audit,
    ) {
    }

    public function list(array $filters, int $page, int $limit): LengthAwarePaginator
    {
        $query = ClassSchedule::query()->with('offering.course', 'lecturer.user');

        foreach (['offeringId' => 'offering_id', 'lecturerId' => 'lecturer_id', 'dayOfWeek' => 'day_of_week', 'classType' => 'class_type'] as $input => $column) {
            if (! empty($filters[$input])) {
                $query->where($column, $filters[$input]);
            }
        }
        if (! empty($filters['venue'])) {
            $query->where('venue', 'like', '%' . $filters['venue'] . '%');
        }
        if (! empty($filters['semesterId'])) {
            $query->whereHas('offering', fn($q) => $q->where('semester_id', $filters['semesterId']));
        }

        // Major-Program Scoping, added 2026-09-22 — same reasoning as
        // ExamTimetableService::list()'s own comment just above its
        // equivalent block.
        if (array_key_exists('majorProgramScopeIds', $filters) && $filters['majorProgramScopeIds'] !== null) {
            $ids = $filters['majorProgramScopeIds'];
            $query->whereHas('offering.course.programCourses.program', fn($q) => $q->whereIn('major_program_id', $ids));
        }

        return $query->orderBy('day_of_week')->orderBy('start_time')->paginate($limit, ['*'], 'page', $page);
    }

    public function find(int $id): ClassSchedule
    {
        return ClassSchedule::query()->with('offering.course', 'lecturer.user')->findOrFail($id);
    }

    public function byOffering(int $offeringId): Collection
    {
        return ClassSchedule::query()->with('offering.course', 'lecturer.user')->where('offering_id', $offeringId)->orderBy('day_of_week')->orderBy('start_time')->get();
    }

    public function bySemester(int $semesterId): Collection
    {
        return ClassSchedule::query()
            ->with('offering.course', 'lecturer.user')
            ->whereHas('offering', fn($q) => $q->where('semester_id', $semesterId))
            ->orderBy('day_of_week')->orderBy('start_time')
            ->get();
    }

    public function byLecturer(int $lecturerId): Collection
    {
        return ClassSchedule::query()->with('offering.course', 'lecturer.user')->where('lecturer_id', $lecturerId)->orderBy('day_of_week')->orderBy('start_time')->get();
    }

    /**
     * timetable_workflow.md §1 — offering must be OPEN/PLANNED, lecturer
     * must be assigned to it, time must be valid, no venue/lecturer conflict.
     */
    public function createSchedule(array $payload, User $admin): ClassSchedule
    {
        /** @var CourseOffering $offering */
        $offering = CourseOffering::query()->findOrFail($payload['offeringId']);
        abort_unless(in_array($offering->status, ['OPEN', 'PLANNED'], true), Response::HTTP_BAD_REQUEST, 'Course offering must be OPEN or PLANNED to schedule classes.');

        $assigned = CourseOfferingLecturer::query()->where('offering_id', $offering->id)->where('lecturer_id', $payload['lecturerId'])->exists();
        abort_unless($assigned, Response::HTTP_BAD_REQUEST, 'This lecturer is not assigned to this course offering.');

        abort_unless($payload['startTime'] < $payload['endTime'], Response::HTTP_BAD_REQUEST, 'startTime must be before endTime.');

        $schedule = DB::transaction(function () use ($offering, $payload) {
            $this->assertNoConflict($offering, $payload['dayOfWeek'], $payload['startTime'], $payload['endTime'], $payload['venue'], $payload['lecturerId']);

            return ClassSchedule::query()->create([
                'offering_id' => $offering->id,
                'lecturer_id' => $payload['lecturerId'],
                'day_of_week' => $payload['dayOfWeek'],
                'start_time' => $payload['startTime'],
                'end_time' => $payload['endTime'],
                'venue' => $payload['venue'],
                'class_type' => $payload['classType'],
            ]);
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'ClassSchedule', 'entityId' => $schedule->id, 'newValues' => $payload]);

        return $schedule->load('offering.course', 'lecturer.user');
    }

    public function updateSchedule(ClassSchedule $schedule, array $payload, User $admin): ClassSchedule
    {
        $offeringId = $payload['offeringId'] ?? $schedule->offering_id;
        $lecturerId = $payload['lecturerId'] ?? $schedule->lecturer_id;
        $dayOfWeek = $payload['dayOfWeek'] ?? $schedule->day_of_week;
        $startTime = $payload['startTime'] ?? $schedule->start_time;
        $endTime = $payload['endTime'] ?? $schedule->end_time;
        $venue = $payload['venue'] ?? $schedule->venue;

        abort_unless($startTime < $endTime, Response::HTTP_BAD_REQUEST, 'startTime must be before endTime.');

        /** @var CourseOffering $offering */
        $offering = CourseOffering::query()->findOrFail($offeringId);
        abort_unless(in_array($offering->status, ['OPEN', 'PLANNED'], true), Response::HTTP_BAD_REQUEST, 'Course offering must be OPEN or PLANNED to schedule classes.');

        $assigned = CourseOfferingLecturer::query()->where('offering_id', $offering->id)->where('lecturer_id', $lecturerId)->exists();
        abort_unless($assigned, Response::HTTP_BAD_REQUEST, 'This lecturer is not assigned to this course offering.');

        $old = $schedule->only(['offering_id', 'lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type']);

        DB::transaction(function () use ($offering, $dayOfWeek, $startTime, $endTime, $venue, $lecturerId, $schedule, $payload) {
            $this->assertNoConflict($offering, $dayOfWeek, $startTime, $endTime, $venue, $lecturerId, $schedule->id);

            $schedule->update(array_filter([
                'offering_id' => $payload['offeringId'] ?? null,
                'lecturer_id' => $payload['lecturerId'] ?? null,
                'day_of_week' => $payload['dayOfWeek'] ?? null,
                'start_time' => $payload['startTime'] ?? null,
                'end_time' => $payload['endTime'] ?? null,
                'venue' => $payload['venue'] ?? null,
                'class_type' => $payload['classType'] ?? null,
            ], static fn($v) => $v !== null));
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'ClassSchedule', 'entityId' => $schedule->id, 'oldValues' => $old, 'newValues' => $schedule->fresh()->only(['offering_id', 'lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type'])]);

        return $schedule->fresh()->load('offering.course', 'lecturer.user');
    }

    public function deleteSchedule(ClassSchedule $schedule, User $admin): void
    {
        $id = $schedule->id;
        $old = $schedule->only(['offering_id', 'lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type']);
        $schedule->delete();
        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'ClassSchedule', 'entityId' => $id, 'oldValues' => $old]);
    }

    /**
     * timetable_workflow.md §2 — enrolled offerings' schedules for a student.
     * Returns `activeSemester: null` (not a 404) when there's no active
     * semester and none was requested, per the workflow's own error table.
     */
    public function studentTimetable(int $studentId, ?int $semesterId, bool $groupByDay): array
    {
        // The student's own term: a new student's admission session, first
        // semester, until it starts (2026-11-24, ActiveTermResolver::studentTerm()).
        $student = \App\Models\User\Student::query()->with('program')->find($studentId);
        $semester = $semesterId !== null
            ? Semester::query()->find($semesterId)
            : ($student !== null ? app(\App\Modules\Academic\Services\ActiveTermResolver::class)->studentTerm($student)['semester'] : null);

        if ($semester === null) {
            return ['activeSemester' => null, 'schedules' => $groupByDay ? (object) [] : []];
        }

        $offeringIds = StudentEnrollment::query()
            ->where('student_id', $studentId)
            ->where('semester_id', $semester->id)
            ->where('status', 'ENROLLED')
            ->pluck('offering_id');

        $schedules = ClassSchedule::query()
            ->with('offering.course', 'lecturer.user')
            ->whereIn('offering_id', $offeringIds)
            ->orderBy('day_of_week')->orderBy('start_time')
            ->get();

        return $this->shapeTimetable($schedules, $groupByDay, $semester);
    }

    /**
     * timetable_workflow.md §3 — offerings the lecturer is assigned to, plus
     * any slot directly assigned to them (co-taught offerings).
     */
    public function lecturerTimetable(int $lecturerId, ?int $semesterId, bool $groupByDay): array
    {
        // A lecturer can teach in several major programs (2026-10-29): the
        // active semester they actually teach in, else the default one.
        $semester = $semesterId !== null
            ? Semester::query()->find($semesterId)
            : (Semester::query()->where('is_active', true)
                ->whereHas('academicSession', fn ($q) => $q->where('is_active', true))
                ->whereIn('id', CourseOffering::query()->whereIn('id', CourseOfferingLecturer::query()->where('lecturer_id', $lecturerId)->select('offering_id'))->select('semester_id'))
                ->orderBy('id')->first() ?? $this->activeSemesterOrNull());

        if ($semester === null) {
            return ['activeSemester' => null, 'schedules' => $groupByDay ? (object) [] : []];
        }

        $offeringIds = CourseOfferingLecturer::query()
            ->where('lecturer_id', $lecturerId)
            ->whereHas('offering', fn($q) => $q->where('semester_id', $semester->id))
            ->pluck('offering_id');

        $schedules = ClassSchedule::query()
            ->with('offering.course', 'lecturer.user')
            ->where(fn($q) => $q->whereIn('offering_id', $offeringIds)->orWhere('lecturer_id', $lecturerId))
            ->whereHas('offering', fn($q) => $q->where('semester_id', $semester->id))
            ->orderBy('day_of_week')->orderBy('start_time')
            ->get();

        return $this->shapeTimetable($schedules, $groupByDay, $semester);
    }

    /**
     * timetable_workflow.md §4 — busy slots + the gaps between them.
     */
    public function venueAvailability(string $venue, string $dayOfWeek, int $semesterId, ?int $excludeScheduleId): array
    {
        $schedules = ClassSchedule::query()
            ->with('offering.course', 'lecturer.user')
            ->whereRaw('LOWER(venue) = ?', [mb_strtolower($venue)])
            ->where('day_of_week', $dayOfWeek)
            ->whereHas('offering', fn($q) => $q->where('semester_id', $semesterId))
            ->when($excludeScheduleId, fn($q) => $q->where('id', '!=', $excludeScheduleId))
            ->orderBy('start_time')
            ->get();

        $busySlots = $schedules->map(fn(ClassSchedule $s) => [
            'startTime' => $s->start_time,
            'endTime' => $s->end_time,
            'courseCode' => $s->offering->course->code,
            'lecturerName' => trim(($s->lecturer->user->first_name ?? '') . ' ' . ($s->lecturer->user->last_name ?? '')),
        ])->values();

        $freeWindows = [];
        $cursor = '00:00';
        foreach ($busySlots as $slot) {
            if ($cursor < $slot['startTime']) {
                $freeWindows[] = ['startTime' => $cursor, 'endTime' => $slot['startTime']];
            }
            $cursor = max($cursor, $slot['endTime']);
        }
        if ($cursor < '23:59') {
            $freeWindows[] = ['startTime' => $cursor, 'endTime' => '23:59'];
        }

        return ['venue' => $venue, 'dayOfWeek' => $dayOfWeek, 'busySlots' => $busySlots->all(), 'freeWindows' => $freeWindows];
    }

    public function distinctVenues(?int $semesterId): array
    {
        $semester = $semesterId !== null ? Semester::query()->find($semesterId) : $this->activeSemesterOrNull();

        if ($semester === null) {
            return [];
        }

        return ClassSchedule::query()
            ->whereHas('offering', fn($q) => $q->where('semester_id', $semester->id))
            ->distinct()
            ->orderBy('venue')
            ->pluck('venue')
            ->all();
    }

    private function shapeTimetable(Collection $schedules, bool $groupByDay, Semester $semester): array
    {
        $shaped = $schedules->map(fn(ClassSchedule $s) => [
            'scheduleId' => $s->id,
            'dayOfWeek' => $s->day_of_week,
            'startTime' => $s->start_time,
            'endTime' => $s->end_time,
            'venue' => $s->venue,
            'classType' => $s->class_type,
            'courseCode' => $s->offering->course->code,
            'courseTitle' => $s->offering->course->title,
            'creditUnits' => $s->offering->course->credit_units,
            'lecturerName' => trim(($s->lecturer->user->first_name ?? '') . ' ' . ($s->lecturer->user->last_name ?? '')),
        ])->values();

        if (! $groupByDay) {
            return ['activeSemester' => $semester->id, 'schedules' => $shaped->all()];
        }

        $grouped = $shaped->groupBy('dayOfWeek');
        $byDay = [];
        foreach (['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'] as $day) {
            $byDay[$day] = $grouped->get($day, collect())->values()->all();
        }

        return ['activeSemester' => $semester->id, 'schedules' => $byDay];
    }

    private function resolveSemester(?int $semesterId): ?Semester
    {
        if ($semesterId !== null) {
            return Semester::query()->find($semesterId);
        }

        return $this->activeSemesterOrNull();
    }

    private function activeSemesterOrNull(): ?Semester
    {
        try {
            return $this->academic->getActiveSemester();
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertNoConflict(CourseOffering $offering, string $dayOfWeek, string $startTime, string $endTime, string $venue, int $lecturerId, ?int $excludeId = null): void
    {
        $overlaps = static fn($query) => $query
            ->where('day_of_week', $dayOfWeek)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->when($excludeId, fn($q) => $q->where('id', '!=', $excludeId));

        $venueConflict = $overlaps(
            ClassSchedule::query()
                ->where('venue', $venue)
                ->whereHas('offering', fn($q) => $q->where('semester_id', $offering->semester_id))
        )->lockForUpdate()->exists();
        abort_if($venueConflict, Response::HTTP_CONFLICT, 'This venue is already booked for an overlapping time slot.');

        $lecturerConflict = $overlaps(ClassSchedule::query()->where('lecturer_id', $lecturerId))->lockForUpdate()->exists();
        abort_if($lecturerConflict, Response::HTTP_CONFLICT, 'This lecturer already has an overlapping class at this time.');
    }
}
