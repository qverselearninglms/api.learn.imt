<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\User;
use App\Models\User\Student;
use App\Models\User\StudentReadmission;
use App\Modules\User\Requests\ReadmitStudentRequest;
use App\Modules\User\Requests\ReverseReadmissionRequest;
use App\Modules\User\Services\ReadmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Readmission and reinstatement (2026-12-03): bring a withdrawn, suspended,
 * rusticated or deferred student back on an approval, into a session and a
 * level, and keep the register. Admins, within their major programmes.
 */
class ReadmissionController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(private readonly ReadmissionService $readmissions) {}

    /** GET /users/students/readmission?search=&status=&majorProgramId= */
    public function candidates(Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ReadmissionService::INACTIVE)],
        ]);

        return response()->json(['data' => $this->readmissions->candidates(
            $this->resolveMajorProgramScopeIds($actor, $request), $request->query('search'), $request->query('status')
        )]);
    }

    /** GET /users/students/readmission/register?search=&majorProgramId= */
    public function register(Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $this->readmissions->register(
            $this->resolveMajorProgramScopeIds($actor, $request), $request->query('search')
        )]);
    }

    /** GET /users/students/{student}/readmission */
    public function show(Request $request, Student $student): JsonResponse
    {
        $this->guard($request, $student);

        return response()->json(['data' => $this->readmissions->options($student)]);
    }

    /** POST /users/students/{student}/readmission */
    public function store(ReadmitStudentRequest $request, Student $student): JsonResponse
    {
        $actor = $this->guard($request, $student);
        $record = $this->readmissions->readmit($student, $request->validated(), $actor);

        return response()->json(['data' => $this->readmissions->entry($record)], 201);
    }

    /** POST /users/students/readmissions/{readmission}/reverse { reason } */
    public function reverse(ReverseReadmissionRequest $request, int $readmission): JsonResponse
    {
        $record = StudentReadmission::query()->findOrFail($readmission);
        $actor = $this->guard($request, Student::query()->findOrFail($record->student_id));

        return response()->json(['data' => $this->readmissions->entry(
            $this->readmissions->reverse($record, $request->validated()['reason'], $actor)
        )]);
    }

    private function admin(Request $request): User
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $actor;
    }

    private function guard(Request $request, Student $student): User
    {
        $actor = $this->admin($request);
        $student->loadMissing('program');
        $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);

        return $actor;
    }
}
