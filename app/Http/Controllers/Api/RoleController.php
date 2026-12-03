<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auth\Permission;
use App\Models\Auth\Role;
use App\Models\User;
use App\Modules\Auth\Requests\CreateRoleRequest;
use App\Modules\Auth\Requests\DuplicateRoleRequest;
use App\Modules\Auth\Requests\ListRolesRequest;
use App\Modules\Auth\Requests\UpdateRoleRequest;
use App\Modules\User\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleController extends Controller
{
    public function index(ListRolesRequest $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = Role::query();
        $search = trim((string) $request->validated('search', ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $paginator = $query
            ->orderBy('name')
            ->paginate($request->validated('limit', 15));

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Role $role): array => $this->serializeRole($role))->all(),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
            ],
        ]);
    }

    public function store(CreateRoleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $payload = $request->validated();
        $this->preventSuperAdminMutation($admin, strtolower($payload['name']));
        $role = Role::query()->create([
            'name' => strtolower($payload['name']),
            'description' => $payload['description'] ?? null,
        ]);

        return response()->json([
            'data' => $this->serializeRole($role),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, Role $role): JsonResponse
    {
        $this->requireAdmin($request);
        $role->load('permissions');

        return response()->json([
            'data' => [
                ...$this->serializeRole($role),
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

    /** Reverse lookup — "which users hold this role" for RoleDetailView's Users tab. */
    public function users(Request $request, Role $role): JsonResponse
    {
        $this->requireAdmin($request);

        $paginator = $role->users()->with('roles')->paginate($request->integer('limit', 15));

        return response()->json([
            'data' => UserResource::collection($paginator->items()),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
            ],
        ]);
    }

    /** POST /auth/roles/{role}/duplicate — clones a role's permission set under a new name, for building a near-identical role without re-picking every permission by hand. */
    public function duplicate(DuplicateRoleRequest $request, Role $role): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $role->loadMissing('permissions');

        $newRole = Role::query()->create([
            'name' => strtolower($payload['name']),
            'description' => $payload['description'] ?? $role->description,
        ]);
        $newRole->permissions()->sync($role->permissions->pluck('id'));

        return response()->json([
            'data' => [
                ...$this->serializeRole($newRole),
                'permissions' => $role->permissions->map(fn(Permission $permission): array => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'description' => $permission->description,
                    'resource' => $permission->resource,
                    'action' => $permission->action,
                ])->values()->all(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function update(UpdateRoleRequest $request, Role $role): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $payload = $request->validated();
        $this->preventSuperAdminMutation($admin, $role->name);
        if (array_key_exists('name', $payload)) {
            $this->preventSuperAdminMutation($admin, strtolower($payload['name']));
        }

        $role->update([
            'name' => array_key_exists('name', $payload) ? strtolower($payload['name']) : $role->name,
            'description' => $payload['description'] ?? $role->description,
        ]);

        return response()->json([
            'data' => $this->serializeRole($role->fresh()),
        ]);
    }

    public function destroy(Request $request, Role $role): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->preventSuperAdminMutation($admin, $role->name);

        $role->delete();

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

    private function serializeRole(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'description' => $role->description,
            'createdAt' => optional($role->created_at)?->toISOString(),
            'updatedAt' => optional($role->updated_at)?->toISOString(),
        ];
    }

    private function preventSuperAdminMutation(User $admin, string $roleName): void
    {
        abort_unless(
            $admin->isSuperAdmin() || strtolower($roleName) !== 'super_admin',
            Response::HTTP_FORBIDDEN,
            'Only a super admin can manage the super_admin role.'
        );
    }
}
