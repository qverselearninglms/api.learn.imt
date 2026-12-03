<?php

namespace App\Modules\Timetable\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Timetable\ExamSchedule;
use App\Models\User;
use App\Modules\Timetable\Requests\CreateExamScheduleRequest;
use App\Modules\Timetable\Requests\UpdateExamScheduleRequest;
use App\Modules\Timetable\Services\ExamTimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Exam Timetable — sandbox/exam-timetable/API_CONTRACTS.md §2-3. */
class ExamScheduleController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly ExamTimetableService $exams)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireStaff($request);

        $filters = $request->only(['semesterId', 'venueId', 'courseOfferingId', 'from', 'to']);
        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // "Exam Timetable" — previously send-only). Resolved here (needs
        // the Request) and passed through as an id list, same division of
        // responsibility as StudentController::index()/listStudents() —
        // ExamTimetableService::list() applies it via the course's
        // many-to-many program mapping, the same relation path
        // CourseOfferingController already scopes offerings through.
        $filters['majorProgramScopeIds'] = $this->resolveMajorProgramScopeIds($user, $request);
        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $this->exams->list($filters, (int) $request->integer('page', 1), $limit);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(ExamSchedule $e) => $this->serialize($e))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    /** GET /timetable/exams/my — Lecturer. Literal route, registered before {id}. */
    public function my(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        return response()->json([
            'data' => $this->exams->my($user)->map(fn(ExamSchedule $e) => $this->serialize($e))->values()->all(),
            // Two-phase progression API_CONTRACTS.md §6 — a student's exam
            // clearance for their active semester; null for staff, or when
            // there's no active semester.
            'exam_clearance' => $this->examClearanceFor($user),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function examClearanceFor(User $user): ?array
    {
        try {
            $student = \App\Models\User\Student::query()->where('user_id', $user->id)->first();
            if ($student === null) {
                return null;
            }
            $clearance = app(\App\Modules\ExamClearance\Services\ExamClearanceService::class);
            $semester = $clearance->activeSemesterFor($student);

            return $semester !== null ? $clearance->forStudent($student, $semester) : null;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Exam clearance could not be computed for the exam timetable', ['userId' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** GET /timetable/exams/check-conflict — advisory only, see ExamTimetableService::checkConflict()'s docblock. */
    public function checkConflict(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $validated = $request->validate([
            'venueId' => ['required', 'integer', 'exists:venues,id'],
            'examDate' => ['required', 'date'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i'],
            'invigilatorIds' => ['sometimes', 'string'],
            'excludeExamId' => ['sometimes', 'integer'],
        ]);

        $invigilatorIds = $request->filled('invigilatorIds')
            ? array_filter(array_map('intval', explode(',', (string) $validated['invigilatorIds'])))
            : [];

        return response()->json($this->exams->checkConflict(
            (int) $validated['venueId'],
            $validated['examDate'],
            $validated['startTime'],
            $validated['endTime'],
            $invigilatorIds,
            $request->filled('excludeExamId') ? (int) $validated['excludeExamId'] : null,
        ));
    }

    public function store(CreateExamScheduleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $exam = $this->exams->create($request->validated(), $admin);

        return response()->json($this->serialize($exam), Response::HTTP_CREATED);
    }

    public function update(UpdateExamScheduleRequest $request, ExamSchedule $exam): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $exam = $this->exams->update($exam, $request->validated(), $admin);

        return response()->json($this->serialize($exam));
    }

    public function destroy(Request $request, ExamSchedule $exam): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->exams->delete($exam, $admin);

        return response()->json(['message' => 'Exam schedule deleted.']);
    }

    private function serialize(ExamSchedule $e): array
    {
        $offering = $e->relationLoaded('courseOffering') ? $e->courseOffering : null;
        $venue = $e->relationLoaded('venue') ? $e->venue : null;

        return [
            'id' => $e->id,
            'courseOfferingId' => $e->course_offering_id,
            'courseCode' => $offering?->course?->code,
            'courseTitle' => $offering?->course?->title,
            'venue' => $venue !== null ? ['id' => $venue->id, 'name' => $venue->name, 'capacity' => $venue->capacity] : null,
            'examDate' => optional($e->exam_date)?->toDateString(),
            'startTime' => $e->start_time,
            'endTime' => $e->end_time,
            'examType' => $e->exam_type,
            'status' => $e->status,
            'invigilatorIds' => $e->invigilator_ids ?? [],
            'notes' => $e->notes,
            'createdAt' => optional($e->created_at)?->toISOString(),
            'updatedAt' => optional($e->updated_at)?->toISOString(),
        ];
    }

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
