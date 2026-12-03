<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auth\Permission;
use App\Models\User;
use App\Modules\Auth\Requests\CreatePermissionRequest;
use App\Modules\Auth\Requests\ListPermissionsRequest;
use App\Modules\Auth\Requests\UpdatePermissionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * auth_README.md's Permissions table lists only GET (list) + POST (create).
 * update() is a deliberate deviation added on explicit user instruction
 * (2026-08-12) — not spec'd, flagged plainly rather than left to blend in.
 */
class PermissionController extends Controller
{
    public function index(ListPermissionsRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $query = Permission::query();

        if (! empty($payload['search'])) {
            $search = trim((string) $payload['search']);
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('resource', 'like', "%{$search}%")
                    ->orWhere('action', 'like', "%{$search}%");
            });
        }

        if (! empty($payload['resource'])) {
            $query->where('resource', $payload['resource']);
        }

        if (! empty($payload['action'])) {
            $query->where('action', $payload['action']);
        }

        if (! empty($payload['module'])) {
            $query->where('module', $payload['module']);
        }

        $paginator = $query->orderBy('module')->orderBy('resource')->orderBy('action')->paginate($payload['limit'] ?? 15);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Permission $permission): array => $this->serializePermission($permission))->all(),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
            ],
        ]);
    }

    public function store(CreatePermissionRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $resource = strtolower($payload['resource']);
        $action = strtolower($payload['action']);

        $permission = Permission::query()->create([
            'name' => "{$resource}.{$action}",
            'description' => $payload['description'] ?? null,
            'resource' => $resource,
            'action' => $action,
            'module' => strtolower($payload['module']),
        ]);

        return response()->json([
            'data' => $this->serializePermission($permission),
        ], Response::HTTP_CREATED);
    }

    /** GET /auth/permissions/:id — same deliberate-deviation footing as update() below (auth_README.md's table only lists list + create). */
    public function show(Request $request, Permission $permission): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->serializePermission($permission)]);
    }

    /**
     * PATCH /auth/permissions/:id — not in auth_README.md's Permissions
     * table (list + create only); added on explicit user instruction to
     * let an already-created permission be corrected without deleting and
     * re-creating it (Permissions has no DELETE either). Same payload
     * shape as store(): `name` stays server-derived from resource+action.
     */
    public function update(UpdatePermissionRequest $request, Permission $permission): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $resource = strtolower($payload['resource']);
        $action = strtolower($payload['action']);

        $permission->update([
            'name' => "{$resource}.{$action}",
            'description' => $payload['description'] ?? null,
            'resource' => $resource,
            'action' => $action,
            'module' => strtolower($payload['module']),
        ]);

        return response()->json([
            'data' => $this->serializePermission($permission),
        ]);
    }

    /**
     * DELETE /auth/permissions/:id — same deliberate-deviation footing as
     * update(). role_permissions cascades on permission delete, so a
     * permission still assigned to any role is blocked (409) rather than
     * silently mass-revoking it from every role holding it — same
     * immutable-once-referenced convention as MajorProgram/Level.
     */
    public function destroy(Request $request, Permission $permission): JsonResponse
    {
        $this->requireAdmin($request);

        abort_if(
            $permission->roles()->exists(),
            Response::HTTP_CONFLICT,
            'Cannot delete a permission that is still assigned to one or more roles. Detach it from every role first.'
        );

        $permission->delete();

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

    private function serializePermission(Permission $permission): array
    {
        return [
            'id' => $permission->id,
            'name' => $permission->name,
            'description' => $permission->description,
            'resource' => $permission->resource,
            'action' => $permission->action,
            'module' => $permission->module,
            'createdAt' => optional($permission->created_at)?->toISOString(),
            'updatedAt' => optional($permission->updated_at)?->toISOString(),
        ];
    }
}
