<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\Faculty;
use App\Models\User;
use App\Modules\Academic\Requests\CreateFacultyRequest;
use App\Modules\Academic\Requests\UpdateFacultyRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class FacultyController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Faculty::query()->with(['dean', 'majorProgram']);

        // A17 — most-specific-plus-derived: a Faculty directly tagged with
        // this major program, OR one derivable through its own
        // Departments/Programs, OR (untagged AND has no Program anywhere
        // under it to derive from) a genuinely institution-wide Faculty.
        // Matches API_CONTRACTS.md §9's 3-way resolution rather than a
        // strict equality filter.
        if ($request->filled('majorProgramId')) {
            $majorProgramId = $request->integer('majorProgramId');
            $query->where(function ($q) use ($majorProgramId) {
                $q->where('major_program_id', $majorProgramId)
                    ->orWhereHas('departments.programs', fn($p) => $p->where('major_program_id', $majorProgramId))
                    ->orWhere(function ($fallback) {
                        $fallback->whereNull('major_program_id')
                            ->whereDoesntHave('departments.programs', fn($p) => $p->whereNotNull('major_program_id'));
                    });
            });
        }

        $faculties = $query->orderBy('name')->get();

        return response()->json(['data' => $faculties->map(fn(Faculty $f) => $this->serialize($f))->values()->all()]);
    }

    public function show(Request $request, Faculty $faculty): JsonResponse
    {
        $this->authenticatedUser($request);
        $faculty->load(['departments', 'dean', 'majorProgram']);

        return response()->json(['data' => [
            ...$this->serialize($faculty),
            'departments' => $faculty->departments->map(fn($d) => ['id' => $d->id, 'name' => $d->name, 'code' => $d->code])->values()->all(),
        ]]);
    }

    /**
     * academic_module_faculty_department_leadership_gaps.md §2 Option B —
     * candidates for Faculty.deanUserId. A Dean isn't scoped to one
     * department/faculty (unlike HOD, which reuses a department's own
     * `lecturers` list), so this is a flat, faculty-agnostic listing of
     * every user holding the 'dean' role — exactly the population
     * UpdateFacultyRequest's own validator already checks deanUserId
     * against.
     */
    public function eligibleDeans(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $deans = User::query()->whereHas('roles', fn($q) => $q->where('name', 'dean'))->orderBy('first_name')->get();

        return response()->json(['data' => $deans->map(fn(User $u) => [
            'id' => $u->id,
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'email' => $u->email,
        ])->values()->all()]);
    }

    public function store(CreateFacultyRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $faculty = Faculty::query()->create([
            'name' => $payload['name'],
            'code' => strtoupper($payload['code']),
            'description' => $payload['description'] ?? null,
            'dean_user_id' => $payload['deanUserId'] ?? null,
            'email' => $payload['email'] ?? null,
            'phone_number' => $payload['phoneNumber'] ?? null,
            'major_program_id' => $payload['majorProgramId'] ?? null,
            'is_active' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Faculty', 'entityId' => $faculty->id, 'newValues' => $payload]);
        Log::info('Faculty created', ['facultyId' => $faculty->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($faculty)], Response::HTTP_CREATED);
    }

    public function update(UpdateFacultyRequest $request, Faculty $faculty): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $faculty->only(['name', 'code', 'description', 'dean_user_id', 'email', 'phone_number', 'major_program_id', 'is_active']);

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('code', $payload)) {
            $updates['code'] = strtoupper($payload['code']);
        }
        if (array_key_exists('description', $payload)) {
            $updates['description'] = $payload['description'];
        }
        if (array_key_exists('deanUserId', $payload)) {
            $updates['dean_user_id'] = $payload['deanUserId'];
        }
        if (array_key_exists('email', $payload)) {
            $updates['email'] = $payload['email'];
        }
        if (array_key_exists('phoneNumber', $payload)) {
            $updates['phone_number'] = $payload['phoneNumber'];
        }
        if (array_key_exists('majorProgramId', $payload)) {
            $updates['major_program_id'] = $payload['majorProgramId'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $faculty->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Faculty', 'entityId' => $faculty->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($faculty->fresh())]);
    }

    public function destroy(Request $request, Faculty $faculty): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = ['isActive' => $faculty->is_active];
        $faculty->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Faculty', 'entityId' => $faculty->id, 'oldValues' => $old, 'newValues' => ['isActive' => false]]);
        Log::info('Faculty deactivated', ['facultyId' => $faculty->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(Faculty $f): array
    {
        return [
            'id' => $f->id,
            'name' => $f->name,
            'code' => $f->code,
            'description' => $f->description,
            'deanUserId' => $f->dean_user_id,
            'dean' => $f->dean === null ? null : [
                'id' => $f->dean->id,
                'firstName' => $f->dean->first_name,
                'lastName' => $f->dean->last_name,
                'email' => $f->dean->email,
            ],
            'email' => $f->email,
            'phoneNumber' => $f->phone_number,
            'majorProgramId' => $f->major_program_id,
            'majorProgram' => $f->majorProgram === null ? null : [
                'id' => $f->majorProgram->id,
                'name' => $f->majorProgram->name,
            ],
            'isActive' => $f->is_active,
            'createdAt' => optional($f->created_at)?->toISOString(),
            'updatedAt' => optional($f->updated_at)?->toISOString(),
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
