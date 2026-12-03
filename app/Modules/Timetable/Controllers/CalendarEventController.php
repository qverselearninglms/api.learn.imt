<?php

namespace App\Modules\Timetable\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Models\User;
use App\Modules\Timetable\Services\CalendarEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read/visibility endpoints for calendar events synced in from Moodle
 * (`MoodleSyncCalendarEvent`) — lectures, deadlines, exams, etc. Listing is
 * staff/admin-only; per-course and "my events" views are scoped to
 * whoever's allowed to see that slice; toggling visibility is admin-only.
 */
class CalendarEventController extends Controller
{
    public function __construct(private readonly CalendarEventService $calendar)
    {
    }

    /** GET /calendar-events — paginated, staff/admin-only, filterable by type/course/date range/visibility. */
    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $filters = $request->only(['eventType', 'courseOfferingId', 'moodleSyncCourseId', 'from', 'to']);
        $filters['isVisible'] = $request->has('isVisible') ? $request->boolean('isVisible') : null;
        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $this->calendar->list($filters, (int) $request->integer('page', 1), $limit);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    /** GET /calendar-events/{id} — any authenticated user. */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->authenticatedUser($request);
        $event = $this->calendar->find($id);

        return response()->json(['data' => $this->serialize($event)]);
    }

    /** GET /calendar-events/upcoming — events in the next N days (default 14, capped at 90), any authenticated user. */
    public function upcoming(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $days = min(max((int) $request->integer('days', 14), 1), 90);
        $events = $this->calendar->upcoming($days);

        return response()->json(['data' => $events->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    /** GET /calendar-events/course/{courseOfferingId} — admin, student, or tutor. */
    public function byCourse(Request $request, int $courseOfferingId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'student', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to view this data.');

        $events = $this->calendar->byCourseOffering($courseOfferingId);

        return response()->json(['data' => $events->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    /** GET /calendar-events/my — the caller's own events (student or tutor), optionally date-bounded. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->requireStudentOrLecturer($request);
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString()) : null;
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString()) : null;

        if ($from === null && $request->filled('days')) {
            $to = now()->addDays(min(max((int) $request->integer('days', 14), 1), 90));
        }

        $events = $this->calendar->myEvents($user, $from, $to);

        return response()->json(['data' => $events->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    /** GET /calendar-events/my/upcoming — the caller's own events in the next 14 days. */
    public function myUpcoming(Request $request): JsonResponse
    {
        $user = $this->requireStudentOrLecturer($request);
        $events = $this->calendar->myEvents($user, now(), now()->addDays(14));

        return response()->json(['data' => $events->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    /** PATCH /calendar-events/{id}/visibility — admin-only, show/hide an event. */
    public function updateVisibility(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $event = $this->calendar->find($id);
        $updated = $this->calendar->toggleVisibility($event, $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    /** Shapes one calendar event for API responses. */
    private function serialize(MoodleSyncCalendarEvent $e): array
    {
        return [
            'id' => $e->id,
            'eventType' => $e->event_type,
            'name' => $e->name,
            'description' => $e->description,
            'startDate' => optional($e->start_date)?->toISOString(),
            'endDate' => optional($e->end_date)?->toISOString(),
            'meetingUrl' => $e->meeting_url,
            'isVisible' => $e->is_visible,
            'courseCode' => $e->course?->courseOffering?->course?->code,
            'courseTitle' => $e->course?->courseOffering?->course?->title,
        ];
    }

    /** Guard clause: 401s if no authenticated user is on the request. */
    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin role. */
    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or staff role. */
    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the student or tutor role. */
    private function requireStudentOrLecturer(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['student', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
