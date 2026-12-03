<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\User\Requests\StudentRecordsFixRequest;
use App\Modules\User\Services\StudentRecordsCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Student records check (2026-11-28), admin and super admin, scoped to the admin's major programmes. */
class StudentRecordsController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly StudentRecordsCheckService $records) {}

    /** GET /users/students/records-check?upToSessionId=&majorProgramId=&ready=&flag=&status=&search= */
    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $upTo = $this->upTo($request->integer('upToSessionId') ?: null);
        $ready = $request->has('ready') && $request->query('ready') !== '' ? $request->boolean('ready') : null;

        return response()->json(['data' => $this->records->check($upTo, $this->resolveMajorProgramScopeIds($admin, $request), [
            'ready' => $ready, 'flag' => $request->query('flag'), 'status' => $request->query('status'), 'search' => $request->query('search'),
        ])]);
    }

    /** POST /users/students/records-check/fix { action, studentIds[], upToSessionId } */
    public function fix(StudentRecordsFixRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $d = $request->validated();
        $scope = $this->resolveMajorProgramScopeIds($admin, $request);
        $ids = Student::query()->whereIn('id', $d['studentIds'])
            ->when($scope !== null, fn ($q) => $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $scope ?: [0])))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();

        return response()->json(['data' => $this->records->fix($d['action'], $ids, $this->upTo((int) $d['upToSessionId']), $admin)]);
    }

    /** POST /users/students/{student}/matric-number { matricNumber, updateMoodle } (2026-11-29). */
    public function changeMatric(\App\Modules\User\Requests\ChangeMatricNumberRequest $request, Student $student): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $scope = $this->resolveMajorProgramScopeIds($admin, $request);
        $student->loadMissing(['user', 'program']);
        abort_if($scope !== null && ! in_array((int) $student->program?->major_program_id, $scope, true), Response::HTTP_FORBIDDEN, 'This student is outside your major programmes.');
        $d = $request->validated();

        return response()->json(['data' => app(\App\Modules\User\Services\StudentMatricService::class)
            ->change($student, $d['matricNumber'], (bool) ($d['updateMoodle'] ?? true), $admin)]);
    }

    /** The session to check up to: given, else the one before the active one, else the active one. */
    private function upTo(?int $id): AcademicSession
    {
        if ($id !== null) {
            return AcademicSession::query()->findOrFail($id);
        }
        $active = AcademicSession::query()->where('is_active', true)->orderByDesc('start_date')->first();
        $before = $active !== null ? AcademicSession::query()->where('start_date', '<', $active->start_date)->orderByDesc('start_date')->first() : null;
        abort_if(($before ?? $active) === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No academic session to check.');

        return $before ?? $active;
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
