<?php

namespace App\Modules\Timetable\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Timetable\Venue;
use App\Models\User;
use App\Modules\Timetable\Requests\CreateVenueRequest;
use App\Modules\Timetable\Requests\UpdateVenueRequest;
use App\Modules\Timetable\Services\ExamTimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exam Timetable — sandbox/exam-timetable/API_CONTRACTS.md §1. The Venue
 * entity's own CRUD, distinct from the class-timetable venue-NAME
 * autocomplete (moved to GET /timetable/venues/names — see
 * ScheduleController::venueNames() — per BACKEND_WORK_STILL_NEEDED
 * (2026-09-14) A1's "Option 1 (preferred)": the two are different things
 * (a free-text label used in ClassSchedule vs. a capacity-aware entity)
 * that happened to collide on the same route.
 */
class VenueController extends Controller
{
    public function __construct(private readonly ExamTimetableService $exams)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $filters = [];
        if ($request->has('isExamHall')) {
            $filters['isExamHall'] = $request->boolean('isExamHall');
        }
        if ($request->has('isActive')) {
            $filters['isActive'] = $request->boolean('isActive');
        }

        return response()->json(['data' => $this->exams->listVenues($filters)->map(fn(Venue $v) => $this->serialize($v))->values()->all()]);
    }

    public function store(CreateVenueRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $venue = $this->exams->createVenue($request->validated(), $admin);

        return response()->json($this->serialize($venue), Response::HTTP_CREATED);
    }

    public function update(UpdateVenueRequest $request, Venue $venue): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $venue = $this->exams->updateVenue($venue, $request->validated(), $admin);

        return response()->json($this->serialize($venue));
    }

    public function destroy(Request $request, Venue $venue): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->exams->deleteVenue($venue, $admin);

        return response()->json(['message' => 'Venue deleted.']);
    }

    private function serialize(Venue $v): array
    {
        return [
            'id' => $v->id,
            'name' => $v->name,
            'capacity' => $v->capacity,
            'location' => $v->location,
            'isExamHall' => $v->is_exam_hall,
            'isActive' => $v->is_active,
            'createdAt' => optional($v->created_at)?->toISOString(),
            'updatedAt' => optional($v->updated_at)?->toISOString(),
        ];
    }

    /** Guard clause: 403s unless the caller holds the admin role. Duplicated per this module's own existing convention (ScheduleController, CalendarEventController) rather than a shared trait. */
    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }
}
