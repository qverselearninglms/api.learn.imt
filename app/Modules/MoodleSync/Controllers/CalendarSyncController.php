<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CalendarSyncController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => MoodleSyncCalendarEvent::query()->with('course.courseOffering.course')->orderBy('start_date')->get()->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    public function byCourse(Request $request, int $courseOfferingId): JsonResponse
    {
        $this->authenticatedUser($request);

        $events = MoodleSyncCalendarEvent::query()
            ->with('course.courseOffering.course')
            ->whereHas('course', fn($q) => $q->where('course_offering_id', $courseOfferingId))
            ->orderBy('start_date')
            ->get();

        return response()->json(['data' => $events->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    public function upcoming(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('student'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');
        $events = $this->sync->getUpcomingEvents($user);

        return response()->json(['data' => collect($events)->map(fn(MoodleSyncCalendarEvent $e) => $this->serialize($e))->values()->all()]);
    }

    public function show(Request $request, MoodleSyncCalendarEvent $calendar): JsonResponse
    {
        $this->authenticatedUser($request);
        $calendar->load('course.courseOffering.course');

        return response()->json(['data' => $this->serialize($calendar)]);
    }

    public function pull(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCalendarEvents(null, $admin)], Response::HTTP_CREATED);
    }

    public function pullOne(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCalendarEvents($moodleCourseId, $admin)], Response::HTTP_CREATED);
    }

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
            'course' => $e->relationLoaded('course') && $e->course !== null ? [
                'moodleShortName' => $e->course->moodle_short_name,
                'courseOffering' => $e->course->courseOffering !== null ? [
                    'course' => ['code' => $e->course->courseOffering->course->code, 'title' => $e->course->courseOffering->course->title],
                ] : null,
            ] : null,
        ];
    }
}
