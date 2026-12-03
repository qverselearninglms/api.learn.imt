<?php

namespace App\Modules\Timetable\Services;

use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * timetable_README.md §5-6. Read-only view over MoodleSyncCalendarEvent
 * (owned/written by the Moodle Sync module).
 */
class CalendarEventService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function list(array $filters, int $page, int $limit): LengthAwarePaginator
    {
        $query = MoodleSyncCalendarEvent::query()->with('course.courseOffering.course');

        if (! empty($filters['eventType'])) {
            $query->where('event_type', $filters['eventType']);
        }
        if (! empty($filters['courseOfferingId'])) {
            $query->whereHas('course', fn($q) => $q->where('course_offering_id', $filters['courseOfferingId']));
        }
        if (! empty($filters['moodleSyncCourseId'])) {
            $query->where('moodle_sync_course_id', $filters['moodleSyncCourseId']);
        }
        if (! empty($filters['from'])) {
            $query->where('start_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->where('start_date', '<=', $filters['to']);
        }
        if (array_key_exists('isVisible', $filters) && $filters['isVisible'] !== null) {
            $query->where('is_visible', (bool) $filters['isVisible']);
        }

        return $query->orderBy('start_date')->paginate($limit, ['*'], 'page', $page);
    }

    public function find(int $id): MoodleSyncCalendarEvent
    {
        return MoodleSyncCalendarEvent::query()->with('course.courseOffering.course')->findOrFail($id);
    }

    public function upcoming(int $days = 14): Collection
    {
        return MoodleSyncCalendarEvent::query()
            ->with('course.courseOffering.course')
            ->where('is_visible', true)
            ->whereBetween('start_date', [now(), now()->addDays($days)])
            ->orderBy('start_date')
            ->get();
    }

    public function byCourseOffering(int $courseOfferingId): Collection
    {
        return MoodleSyncCalendarEvent::query()
            ->with('course.courseOffering.course')
            ->whereHas('course', fn($q) => $q->where('course_offering_id', $courseOfferingId))
            ->orderBy('start_date')
            ->get();
    }

    /**
     * timetable_workflow.md §6 — site-wide events merged with the user's
     * course events (via enrollments for students, teaching assignments for
     * lecturers), deduplicated by moodleEventId, sorted ascending.
     */
    public function myEvents(User $user, ?Carbon $from, ?Carbon $to): Collection
    {
        $from ??= now();
        $to ??= now()->addDays(14);

        $moodleSyncCourseIds = $this->resolveUserCourseIds($user);

        return MoodleSyncCalendarEvent::query()
            ->with('course.courseOffering.course')
            ->where('is_visible', true)
            ->whereBetween('start_date', [$from, $to])
            ->where(fn($q) => $q->whereNull('moodle_sync_course_id')->orWhereIn('moodle_sync_course_id', $moodleSyncCourseIds))
            ->orderBy('start_date')
            ->get()
            ->unique('moodle_event_id')
            ->values();
    }

    public function toggleVisibility(MoodleSyncCalendarEvent $event, User $admin): MoodleSyncCalendarEvent
    {
        $oldVisible = $event->is_visible;
        $event->update(['is_visible' => ! $event->is_visible]);
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'MoodleSyncCalendarEvent', 'entityId' => $event->id, 'oldValues' => ['isVisible' => $oldVisible], 'newValues' => ['isVisible' => $event->is_visible]]);

        return $event->fresh();
    }

    private function resolveUserCourseIds(User $user): Collection
    {
        $user->loadMissing(['student', 'lecturer']);

        $offeringIds = collect();

        if ($user->student !== null) {
            $offeringIds = StudentEnrollment::query()->where('student_id', $user->student->id)->where('status', 'ENROLLED')->pluck('offering_id');
        } elseif ($user->lecturer !== null) {
            $offeringIds = CourseOfferingLecturer::query()->where('lecturer_id', $user->lecturer->id)->pluck('offering_id');
        }

        if ($offeringIds->isEmpty()) {
            return collect();
        }

        return MoodleSyncCourse::query()->whereIn('course_offering_id', $offeringIds)->pluck('id');
    }
}
