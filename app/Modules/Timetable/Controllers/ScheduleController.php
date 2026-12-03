<?php

namespace App\Modules\Timetable\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Course\ClassSchedule;
use App\Models\User;
use App\Modules\Timetable\Requests\CreateScheduleRequest;
use App\Modules\Timetable\Requests\UpdateScheduleRequest;
use App\Modules\Timetable\Services\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class-schedule (timetable slot) CRUD plus the various "give me a
 * timetable" views: by offering/semester/lecturer, a caller's own personal
 * timetable, a specific student's/lecturer's timetable, and venue
 * availability checks. Writes are admin-only; reads are scoped per method.
 */
class ScheduleController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly TimetableService $timetable)
    {
    }

    /** GET /schedules — paginated, staff/admin-only, filterable by semester/offering/lecturer/day/venue/type. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireStaff($request);

        $filters = $request->only(['semesterId', 'offeringId', 'lecturerId', 'dayOfWeek', 'venue', 'classType']);
        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // "Class Schedules admin CRUD" — previously send-only). Same
        // division of responsibility as ExamScheduleController::index().
        $filters['majorProgramScopeIds'] = $this->resolveMajorProgramScopeIds($user, $request);
        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $this->timetable->list($filters, (int) $request->integer('page', 1), $limit);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(ClassSchedule $s) => $this->serialize($s))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    /** GET /schedules/{id} — admin, staff, or tutor. */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->requireStaffOrLecturer($request);
        $schedule = $this->timetable->find($id);

        return response()->json(['data' => $this->serialize($schedule)]);
    }

    /** POST /schedules — admin-only, create a new class slot (offering/lecturer/day/time/venue). */
    public function store(CreateScheduleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $schedule = $this->timetable->createSchedule($request->validated(), $admin);

        return response()->json(['data' => $this->serialize($schedule)], Response::HTTP_CREATED);
    }

    /** PATCH /schedules/{id} — admin-only. */
    public function update(UpdateScheduleRequest $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $schedule = $this->timetable->find($id);
        $updated = $this->timetable->updateSchedule($schedule, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    /** DELETE /schedules/{id} — admin-only. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->timetable->deleteSchedule($this->timetable->find($id), $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /** GET /schedules/offering/{offeringId} — every schedule slot for one course offering. */
    public function byOffering(Request $request, int $offeringId): JsonResponse
    {
        $this->requireStaffOrLecturer($request);
        $schedules = $this->timetable->byOffering($offeringId);

        return response()->json(['data' => $schedules->map(fn(ClassSchedule $s) => $this->serialize($s))->values()->all()]);
    }

    /** GET /schedules/semester/{semesterId} — staff/admin-only, every schedule slot in one semester. */
    public function bySemester(Request $request, int $semesterId): JsonResponse
    {
        $this->requireStaff($request);
        $schedules = $this->timetable->bySemester($semesterId);

        return response()->json(['data' => $schedules->map(fn(ClassSchedule $s) => $this->serialize($s))->values()->all()]);
    }

    /** GET /schedules/lecturer/{lecturerId} — staff/admin-only, one lecturer's teaching slots. */
    public function byLecturer(Request $request, int $lecturerId): JsonResponse
    {
        $this->requireStaff($request);
        $schedules = $this->timetable->byLecturer($lecturerId);

        return response()->json(['data' => $schedules->map(fn(ClassSchedule $s) => $this->serialize($s))->values()->all()]);
    }

    /** GET /schedules/my — the caller's own timetable, resolved from whichever profile (student or lecturer) they have. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->requireStudentOrLecturer($request);
        $user->loadMissing(['student', 'lecturer']);

        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : null;
        $groupByDay = $request->boolean('groupByDay');

        if ($user->student !== null) {
            return response()->json($this->timetable->studentTimetable($user->student->id, $semesterId, $groupByDay));
        }

        if ($user->lecturer !== null) {
            return response()->json($this->timetable->lecturerTimetable($user->lecturer->id, $semesterId, $groupByDay));
        }

        abort(Response::HTTP_FORBIDDEN, 'Only students and lecturers have a personal timetable.');
    }

    /** GET /schedules/student/{studentId} — staff/admin-only, one student's timetable. */
    public function student(Request $request, int $studentId): JsonResponse
    {
        $this->requireStaff($request);
        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : null;

        return response()->json($this->timetable->studentTimetable($studentId, $semesterId, $request->boolean('groupByDay')));
    }

    /** GET /schedules/lecturer/{lecturerId}/timetable — staff/admin-only, one lecturer's timetable. */
    public function lecturer(Request $request, int $lecturerId): JsonResponse
    {
        $this->requireStaff($request);
        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : null;

        return response()->json($this->timetable->lecturerTimetable($lecturerId, $semesterId, $request->boolean('groupByDay')));
    }

    /** GET /schedules/venue-availability — admin-only, checks whether a venue is free at a given day/semester. */
    public function venueAvailability(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $request->validate([
            'venue' => ['required', 'string'],
            'dayOfWeek' => ['required', 'in:MONDAY,TUESDAY,WEDNESDAY,THURSDAY,FRIDAY,SATURDAY,SUNDAY'],
            'semesterId' => ['required', 'integer'],
            'excludeScheduleId' => ['nullable', 'integer'],
        ]);

        return response()->json($this->timetable->venueAvailability(
            $request->string('venue')->toString(),
            $request->string('dayOfWeek')->toString(),
            $request->integer('semesterId'),
            $request->filled('excludeScheduleId') ? $request->integer('excludeScheduleId') : null,
        ));
    }

    /**
     * GET /timetable/venues/names — staff/admin-only, distinct free-text
     * venue names in use on ClassSchedule, optionally scoped to a
     * semester. Moved from GET /timetable/venues per
     * BACKEND_WORK_STILL_NEEDED (2026-09-14) A1's "Option 1 (preferred)":
     * that path is now the exam Venue entity's own CRUD
     * (VenueController) — a different, capacity-aware concept that
     * happened to collide on the same route. This one stays a plain
     * string-list autocomplete; nothing else about it changed.
     */
    public function venueNames(Request $request): JsonResponse
    {
        $this->requireStaff($request);
        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : null;

        return response()->json(['data' => $this->timetable->distinctVenues($semesterId)]);
    }

    /** Shapes one schedule slot for API responses. */
    private function serialize(ClassSchedule $s): array
    {
        return [
            'id' => $s->id,
            'offeringId' => $s->offering_id,
            'lecturerId' => $s->lecturer_id,
            'dayOfWeek' => $s->day_of_week,
            'startTime' => $s->start_time,
            'endTime' => $s->end_time,
            'venue' => $s->venue,
            'classType' => $s->class_type,
            'course' => $s->relationLoaded('offering') && $s->offering !== null ? ['code' => $s->offering->course->code, 'title' => $s->offering->course->title] : null,
            'lecturerName' => $s->relationLoaded('lecturer') && $s->lecturer !== null ? trim(($s->lecturer->user->first_name ?? '') . ' ' . ($s->lecturer->user->last_name ?? '')) : null,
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

    /** Guard clause: 403s unless the caller holds the admin, staff, or tutor role. */
    private function requireStaffOrLecturer(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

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
