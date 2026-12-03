<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\Auth\Requests\AssignRolesRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class UserRoleController extends Controller
{
    public function index(Request $request, int $userId): JsonResponse
    {
        $this->requireAdmin($request);
        $targetUser = $this->findUser($userId);
        $rows = UserRole::query()->where('user_id', $targetUser->id)->with(['role', 'majorProgram'])->get();

        return response()->json([
            'data' => $rows->map(fn(UserRole $row): array => [
                'id' => $row->role->id,
                'name' => $row->role->name,
                'majorProgramId' => $row->major_program_id,
                'majorProgramName' => $row->majorProgram?->name,
            ])->values()->all(),
        ]);
    }

    public function store(AssignRolesRequest $request, int $userId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $targetUser = $this->findUser($userId);
        $roleIds = $request->validated('roleIds');
        $majorProgramIds = $request->validated('majorProgramIds') ?? [];
        $this->preventSuperAdminAssignment($admin, $roleIds);

        // A49 §3 — tutor, hod and dean grants are always unscoped. Rejecting rather than
        // silently dropping the scope is clearer than a grant that quietly doesn't do what the
        // caller asked for.
        if ($majorProgramIds !== []) {
            $unscopableNames = Role::query()->whereIn('id', $roleIds)->whereIn('name', ['tutor', 'hod', 'dean'])->pluck('name');
            abort_if(
                $unscopableNames->isNotEmpty(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'ROLE_NOT_MAJOR_PROGRAM_SCOPED: ' . $unscopableNames->implode(', ') . ' cannot be granted with a major-program scope — these roles are always unscoped.'
            );
        }

        if ($majorProgramIds === []) {
            // Unchanged existing path — unscoped grants, today's behavior.
            $targetUser->roles()->syncWithoutDetaching($roleIds);
        } else {
            // Major-Program Scoping, API_CONTRACTS.md §4 — cross-product:
            // every roleId scoped to every majorProgramId.
            DB::transaction(function () use ($targetUser, $roleIds, $majorProgramIds) {
                foreach ($roleIds as $roleId) {
                    foreach ($majorProgramIds as $majorProgramId) {
                        UserRole::query()->updateOrCreate([
                            'user_id' => $targetUser->id,
                            'role_id' => $roleId,
                            'major_program_id' => $majorProgramId,
                        ]);
                    }
                }
            });
        }

        $this->syncMoodleRolesLater($targetUser->id, null);

        $grants = UserRole::query()
            ->where('user_id', $targetUser->id)
            ->whereIn('role_id', $roleIds)
            ->with(['role', 'majorProgram'])
            ->get();

        return response()->json([
            'message' => 'Roles assigned successfully.',
            'userId' => $targetUser->id,
            'grants' => $grants->map(fn(UserRole $row) => [
                'roleId' => $row->role_id,
                'roleName' => $row->role->name,
                'majorProgramId' => $row->major_program_id,
                'majorProgramName' => $row->majorProgram?->name,
            ])->values()->all(),
        ], Response::HTTP_CREATED);
    }

    public function destroy(Request $request, int $userId, int $roleId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $targetUser = $this->findUser($userId);
        $this->preventSuperAdminAssignment($admin, [$roleId]);

        $targetUser->roles()->detach($roleId);
        $this->syncMoodleRolesLater($targetUser->id, Role::query()->whereKey($roleId)->value('name'));

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * Moodle site roles follow portal roles (2026-11-27): admin -> Manager,
     * super_admin -> site administrator. After the response; never fails
     * the request.
     */
    private function syncMoodleRolesLater(int $userId, ?string $removedRole): void
    {
        dispatch(static function () use ($userId, $removedRole) {
            try {
                $user = User::query()->find($userId);
                if ($user === null) {
                    return;
                }
                $roles = app(\App\Modules\MoodleSync\Services\MoodleSiteRoleService::class);
                if ($removedRole !== null) {
                    $roles->revoke($user, $removedRole);
                } else {
                    $roles->grant($user);
                    $roles->enrolInAllCourses($user);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Moodle site role sync failed', ['userId' => $userId, 'error' => $e->getMessage()]);
            }
        })->afterResponse();
    }

    private function findUser(int $userId): User
    {
        return User::query()->with('roles')->findOrFail($userId);
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function preventSuperAdminAssignment(User $admin, array $roleIds): void
    {
        if ($admin->isSuperAdmin()) {
            return;
        }

        abort_unless(
            ! Role::query()->whereIn('id', $roleIds)->where('name', 'super_admin')->exists(),
            Response::HTTP_FORBIDDEN,
            'Only a super admin can assign or remove the super_admin role.'
        );
    }
}
