<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\User\Student;
use App\Modules\User\Requests\ListStudentsRequest;
use App\Modules\User\Requests\UpdateStudentRequest;
use App\Modules\User\Resources\StudentResource;
use App\Modules\User\Services\UserModuleService;
use App\Modules\User\Support\StudentListEmpty;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(private readonly UserModuleService $service) {}

    public function index(ListStudentsRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        // A49 §9 — tutor/hod/dean may now list students, limited to the programs they teach in
        // or head (never every major program they'd otherwise be unrestricted in, since these
        // three roles carry no major-program scope at all).
        $this->requireRolesOrPermission($actor, ['admin', 'staff', 'tutor', 'hod', 'dean'], 'students.view');

        $filters = $request->validated();
        $actor->loadMissing('roles');
        $headRoles = array_intersect($actor->roles->pluck('name')->map(fn ($n) => strtolower($n))->all(), ['tutor', 'hod', 'dean']);

        if ($headRoles !== [] && ! $actor->hasAnyRole(['admin', 'staff'])) {
            $filters['programScopeIds'] = app(\App\Modules\Academic\Services\TeachingScopeResolver::class)->programIds($actor);
        } else {
            $filters['majorProgramScopeIds'] = $this->resolveMajorProgramScopeIds($actor, $request);
        }

        $page = $this->service->listStudents($filters);
        $response = $this->paginatedResponse($page, StudentResource::class);

        // An empty list says why and how to fix it (2026-11-12), unless the
        // caller's own search/status/programme/level filter emptied it.
        $ownFilters = ['search', 'status', 'programId', 'currentLevelId', 'level', 'facultyName', 'departmentName'];
        if ($page->total() === 0 && collect($ownFilters)->every(fn ($k) => ($filters[$k] ?? null) === null)) {
            $body = $response->getData(true);
            $body['meta']['empty'] = StudentListEmpty::explain(
                $filters['majorProgramScopeIds'] ?? null,
                $filters['programScopeIds'] ?? null,
                isset($filters['majorProgramId']) ? (int) $filters['majorProgramId'] : null,
            );
            $response->setData($body);
        }

        return $response;
    }

    public function show(Request $request, Student $student): JsonResponse
    {
        $actor = $this->actor($request);
        $student = $this->service->getStudent($student);

        $this->requireSelfOrRoles($actor, $student->user_id, ['admin', 'staff']);

        // Self-access is exempt — see ScopesByMajorProgram's own note.
        if ($actor->id !== $student->user_id) {
            $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);
        }

        return $this->resourceResponse(new StudentResource($student));
    }

    /**
     * MISSING_BACKEND_APIS.md §1.1 — resolves the current JWT's own
     * Student record. GET /auth/me returns only User fields, and GET
     * /users/students/{id} needs the caller to already know their own
     * Student.id, which a freshly-authenticated student has no way to
     * obtain otherwise. 404s (not 403) for a non-student caller — there is
     * no Student record to find, which is the accurate status either way.
     */
    public function me(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $student = Student::query()->where('user_id', $actor->id)->firstOrFail();

        return $this->resourceResponse(new StudentResource($this->service->getStudent($student)));
    }

    public function update(UpdateStudentRequest $request, Student $student): JsonResponse
    {
        $actor = $this->actor($request);
        $student = $this->service->getStudent($student);

        $this->requireSelfOrRoles($actor, $student->user_id, ['admin']);

        // Bug fixed 2026-09-16, direct product instruction: index()/show()
        // already enforced major-program scope, but update() never did —
        // a scoped admin could edit an out-of-scope student directly by
        // id, bypassing the list-level filtering. Same self-access
        // exemption show() already uses.
        if ($actor->id !== $student->user_id) {
            $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);
        }

        $payload = $request->validated();

        // A scoped admin can only move a student into a programme they also cover.
        if (isset($payload['programId']) && (int) $payload['programId'] !== (int) $student->program_id && $actor->id !== $student->user_id) {
            $this->assertMajorProgramInScope($actor, \App\Models\Academic\Program::query()->whereKey($payload['programId'])->value('major_program_id'));
        }

        // Backend brief item 1 (2026-09-28): a student's own self-update may
        // only touch contact fields. status, level and every other academic
        // field are decisions with real approval chains (deferment,
        // withdrawal, change of programme — sandbox/student-requests) and
        // financial consequences; a student editing their own record must
        // never be able to set them directly. Staff/admin acting on a
        // student are unaffected.
        if ($actor->id === $student->user_id && ! $actor->hasAnyRole('admin')) {
            $selfEditable = ['contactAddress', 'permanentAddress', 'guardianName', 'guardianPhone', 'guardianEmail', 'guardianAddress', 'phoneNumber'];
            $notSelfEditable = array_diff(array_keys($payload), $selfEditable);
            if ($notSelfEditable !== []) {
                throw \App\Modules\User\Exceptions\UserException::make(
                    'FIELD_NOT_SELF_EDITABLE',
                    'You cannot change these fields on your own record: ' . implode(', ', $notSelfEditable) . '. Academic and status changes go through the registry.'
                );
            }
        }

        return $this->resourceResponse(new StudentResource(
            $this->service->updateStudent($student, $payload, $actor, $request)
        ));
    }

    public function findByMatricNumber(Request $request, string $matricNumber): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin', 'staff']);

        $student = $this->service->findStudentByMatricNumber($matricNumber);
        // Same fix as show()/update() above — a matric-number lookup is
        // still direct access to one specific student's record.
        $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);

        return $this->resourceResponse(new StudentResource($student));
    }

    /**
     * POST /users/students/promote/{userId} — Admin escape hatch, added
     * 2026-09-17. See UserModuleService::promoteApplicantToStudent()'s own
     * docblock — unblocks a user who paid tuition before the
     * createStudentForUser() fix shipped and is stuck as "Applicant"
     * despite having fully paid.
     */
    public function promote(Request $request, int $userId): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $this->resourceResponse(new StudentResource(
            $this->service->promoteApplicantToStudent($userId)
        ));
    }
}
