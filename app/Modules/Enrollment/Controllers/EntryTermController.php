<?php

namespace App\Modules\Enrollment\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Enrollment\Exceptions\EnrollmentException;
use App\Modules\Enrollment\Requests\EntryTermAdmissionSessionRequest;
use App\Modules\Enrollment\Requests\EntryTermDropAllRequest;
use App\Modules\Enrollment\Requests\EntryTermDropRequest;
use App\Modules\Enrollment\Requests\EntryTermLevelRequest;
use App\Modules\Enrollment\Services\EntryTermService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * New students' entry term (2026-11-24), admin and super admin: find new
 * students registered outside their admission session or at the wrong
 * level, drop the wrong registrations and correct the level, so they see
 * their admission session's first-semester courses and register themselves.
 * Scoped to the caller's major programs.
 */
class EntryTermController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly EntryTermService $entryTerm) {}

    /** GET /enrollments/entry-term?majorProgramId=&search=&issue=&page=&limit= */
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $rows = $this->entryTerm->scan($this->resolveMajorProgramScopeIds($user, $request), $request->string('search')->toString() ?: null);

        $issue = $request->string('issue')->toString();
        if (in_array($issue, [EntryTermService::ISSUE_WRONG_TERM, EntryTermService::ISSUE_LEVEL], true)) {
            $rows = array_values(array_filter($rows, fn (array $r) => in_array($issue, $r['issues'], true)));
        }

        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);
        $total = count($rows);

        return response()->json([
            'data' => array_slice($rows, ($page - 1) * $limit, $limit),
            'meta' => [
                'total' => $total, 'page' => $page, 'limit' => $limit, 'totalPages' => (int) max(1, ceil($total / $limit)),
                'wrongRegistrations' => array_sum(array_map(fn (array $r) => count($r['wrongRegistrations']), $rows)),
                'levelMismatches' => count(array_filter($rows, fn (array $r) => in_array(EntryTermService::ISSUE_LEVEL, $r['issues'], true))),
            ],
        ]);
    }

    /** GET /enrollments/entry-term/students/{studentId} */
    public function show(Request $request, int $studentId): JsonResponse
    {
        $student = $this->scopedStudent($this->requireAdmin($request), $studentId);

        return response()->json(['data' => $this->describeOrFail($student)]);
    }

    /** POST /enrollments/entry-term/students/{studentId}/drop */
    public function drop(EntryTermDropRequest $request, int $studentId): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $student = $this->scopedStudent($user, $studentId);
        $data = $request->validated();

        $dropped = $this->entryTerm->dropWrong($student, isset($data['enrollmentIds']) ? array_map('intval', $data['enrollmentIds']) : null, $user, $data['reason'] ?? null);

        return response()->json(['data' => ['droppedEnrollmentIds' => $dropped, 'student' => $this->describeOrFail($student->fresh())]]);
    }

    /** POST /enrollments/entry-term/drop-all: every listed student's wrong registrations (the command's --apply). */
    public function dropAll(EntryTermDropAllRequest $request): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $data = $request->validated();

        $dropped = 0;
        $students = 0;
        foreach ($this->entryTerm->scan($this->resolveMajorProgramScopeIds($user, $request)) as $row) {
            if ($row['wrongRegistrations'] === []) {
                continue;
            }
            $student = Student::query()->findOrFail($row['studentId']);
            $dropped += count($this->entryTerm->dropWrong($student, null, $user, $data['reason'] ?? null));
            $students++;
        }

        return response()->json(['data' => ['droppedRegistrations' => $dropped, 'students' => $students]]);
    }

    /** PATCH /enrollments/entry-term/students/{studentId}/level */
    public function setLevel(EntryTermLevelRequest $request, int $studentId): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $student = $this->scopedStudent($user, $studentId);

        $this->entryTerm->setLevel($student, Level::query()->findOrFail((int) $request->validated()['levelId']), $user);

        return response()->json(['data' => $this->describeOrFail($student->fresh())]);
    }

    /** PATCH /enrollments/entry-term/students/{studentId}/admission-session { sessionId|null } */
    public function setAdmissionSession(EntryTermAdmissionSessionRequest $request, int $studentId): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $student = $this->scopedStudent($user, $studentId);
        $sessionId = $request->validated()['sessionId'] ?? null;
        $session = $sessionId !== null ? AcademicSession::query()->findOrFail((int) $sessionId) : null;

        $this->entryTerm->setEntrySession($student, $session, $user);

        return response()->json(['data' => $this->entryTerm->lookup($student->fresh())]);
    }

    private function describeOrFail(Student $student): array
    {
        return $this->entryTerm->describe($student)
            ?? throw EnrollmentException::make('NOT_A_NEW_STUDENT', 'This student is not a new student: their registrations follow the active term.');
    }

    private function scopedStudent(User $user, int $studentId): Student
    {
        $student = Student::query()->with('program')->find($studentId)
            ?? throw EnrollmentException::make('STUDENT_NOT_FOUND', 'Student not found.', Response::HTTP_NOT_FOUND);
        $this->assertMajorProgramInScope($user, $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null);

        return $student;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
