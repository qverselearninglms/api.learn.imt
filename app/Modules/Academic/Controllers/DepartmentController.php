<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\Department;
use App\Models\User;
use App\Modules\Academic\Requests\CreateDepartmentRequest;
use App\Modules\Academic\Requests\UpdateDepartmentRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class DepartmentController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Department::query();
        if ($request->filled('facultyId')) {
            $query->where('faculty_id', $request->integer('facultyId'));
        }

        // Direct request, 2026-09-24: "the form should be dynamic and in
        // sync with their exact structure" — a major program with no
        // Faculty layer at all (e.g. Certificate/Foundational
        // Programmes' real Moodle-mirrored structure) can still
        // legitimately have Departments attached with a null facultyId
        // (relaxed for the Multi-Structure Portal restructure). Same
        // most-specific-plus-derived resolution as FacultyController's
        // own ?majorProgramId= filter (A17), one tier down: a Department
        // whose own Faculty is tagged with this major program, OR one
        // derivable through its own Programs, OR (untagged AND has no
        // Program anywhere under it to derive from) a genuinely
        // institution-wide Department.
        if ($request->filled('majorProgramId')) {
            $majorProgramId = $request->integer('majorProgramId');
            $query->where(function ($q) use ($majorProgramId) {
                $q->where('major_program_id', $majorProgramId)
                    ->orWhereHas('faculty', fn($f) => $f->where('major_program_id', $majorProgramId))
                    ->orWhereHas('programs', fn($p) => $p->where('major_program_id', $majorProgramId))
                    ->orWhere(function ($fallback) {
                        $fallback->whereNull('major_program_id')->whereDoesntHave('faculty', fn($f) => $f->whereNotNull('major_program_id'))
                            ->whereDoesntHave('programs', fn($p) => $p->whereNotNull('major_program_id'));
                    });
            });
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(Department $d) => $this->serialize($d))->values()->all()]);
    }

    public function show(Request $request, Department $department): JsonResponse
    {
        $this->authenticatedUser($request);
        $department->load(['programs', 'lecturers.user']);

        return response()->json(['data' => [
            ...$this->serialize($department),
            'programs' => $department->programs->map(fn($p) => ['id' => $p->id, 'name' => $p->name, 'code' => $p->code])->values()->all(),
            'lecturers' => $department->lecturers->map(fn($l) => [
                'id' => $l->id,
                'staffNumber' => $l->staff_number,
                'name' => trim(($l->user->first_name ?? '') . ' ' . ($l->user->last_name ?? '')),
            ])->values()->all(),
        ]]);
    }

    public function store(CreateDepartmentRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $department = Department::query()->create([
            'faculty_id' => $payload['facultyId'] ?? null,
            'major_program_id' => $this->resolveMajorProgramId($payload),
            'parent_academic_unit_id' => $payload['parentAcademicUnitId'] ?? null,
            'name' => $payload['name'],
            'code' => strtoupper($payload['code']),
            'description' => $payload['description'] ?? null,
            'hod_user_id' => $payload['hodUserId'] ?? null,
            'email' => $payload['email'] ?? null,
            'phone_number' => $payload['phoneNumber'] ?? null,
            'is_active' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Department', 'entityId' => $department->id, 'newValues' => $payload]);
        Log::info('Department created', ['departmentId' => $department->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($department)], Response::HTTP_CREATED);
    }

    public function update(UpdateDepartmentRequest $request, Department $department): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $department->only(['faculty_id', 'major_program_id', 'parent_academic_unit_id', 'name', 'code', 'description', 'hod_user_id', 'email', 'phone_number', 'is_active']);

        $updates = [];
        if (array_key_exists('facultyId', $payload)) {
            $updates['faculty_id'] = $payload['facultyId'];
        }
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('code', $payload)) {
            $updates['code'] = strtoupper($payload['code']);
        }
        if (array_key_exists('description', $payload)) {
            $updates['description'] = $payload['description'];
        }
        if (array_key_exists('hodUserId', $payload)) {
            $updates['hod_user_id'] = $payload['hodUserId'];
        }
        if (array_key_exists('majorProgramId', $payload)) {
            $updates['major_program_id'] = $payload['majorProgramId'];
        }
        if (array_key_exists('parentAcademicUnitId', $payload)) {
            $updates['parent_academic_unit_id'] = $payload['parentAcademicUnitId'];
        }
        if (array_key_exists('email', $payload)) {
            $updates['email'] = $payload['email'];
        }
        if (array_key_exists('phoneNumber', $payload)) {
            $updates['phone_number'] = $payload['phoneNumber'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $department->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Department', 'entityId' => $department->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($department->fresh())]);
    }

    public function destroy(Request $request, Department $department): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = ['isActive' => $department->is_active];
        $department->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Department', 'entityId' => $department->id, 'oldValues' => $old, 'newValues' => ['isActive' => false]]);
        Log::info('Department deactivated', ['departmentId' => $department->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /** A25: a direct majorProgramId is honoured only when there is no Faculty to derive it from. */
    private function resolveMajorProgramId(array $payload): ?int
    {
        if (! empty($payload['facultyId'])) {
            return \App\Models\Academic\Faculty::query()->whereKey($payload['facultyId'])->value('major_program_id');
        }

        return $payload['majorProgramId'] ?? null;
    }

    private function serialize(Department $d): array
    {
        return [
            'id' => $d->id,
            'facultyId' => $d->faculty_id,
            'majorProgramId' => $d->major_program_id,
            'parentAcademicUnitId' => $d->parent_academic_unit_id,
            'name' => $d->name,
            'code' => $d->code,
            'description' => $d->description,
            'hodUserId' => $d->hod_user_id,
            'email' => $d->email,
            'phoneNumber' => $d->phone_number,
            'isActive' => $d->is_active,
            'createdAt' => optional($d->created_at)?->toISOString(),
            'updatedAt' => optional($d->updated_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
