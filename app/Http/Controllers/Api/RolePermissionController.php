<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auth\Permission;
use App\Models\Auth\Role;
use App\Models\User;
use App\Modules\Auth\Requests\SyncRolePermissionsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role-Permission Assignments section of auth_README.md lists exactly two
 * operations: POST (assign) and DELETE (remove one). No index route — a
 * role's permissions are read via RoleController::show ("Get role details
 * with permissions").
 */
class RolePermissionController extends Controller
{
    public function assign(SyncRolePermissionsRequest $request, Role $role): JsonResponse
    {
        $this->requireAdmin($request);
        $permissionIds = $request->validated('permissionIds');

        $role->permissions()->syncWithoutDetaching($permissionIds);
        $role->load('permissions');

        return response()->json([
            'data' => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'permissions' => $role->permissions->map(fn(Permission $permission): array => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'description' => $permission->description,
                    'resource' => $permission->resource,
                    'action' => $permission->action,
                ])->values()->all(),
            ],
        ]);
    }

    public function detach(Request $request, Role $role, Permission $permission): JsonResponse
    {
        $this->requireAdmin($request);

        $role->permissions()->detach($permission->id);

        return response()->json(status: Response::HTTP_NO_CONTENT);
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
