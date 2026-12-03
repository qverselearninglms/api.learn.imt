<?php

namespace App\Modules\User\Controllers;

use App\Models\User;
use App\Modules\User\Requests\ListUsersRequest;
use App\Modules\User\Requests\UpdateUserRequest;
use App\Modules\User\Resources\UserResource;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends BaseUserController
{
    public function __construct(private readonly UserModuleService $service) {}

    public function index(ListUsersRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $this->paginatedResponse(
            $this->service->listUsers($request->validated()),
            UserResource::class
        );
    }

    /** GET /users/stats — admin dashboard aggregate. Literal route, registered before {user}. */
    public function stats(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRolesOrPermission($actor, ['admin'], 'users.view');

        return response()->json(['data' => $this->service->getStats()]);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $this->resourceResponse(new UserResource($this->service->getUser($user)));
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $this->resourceResponse(new UserResource(
            $this->service->updateUser($user, $request->validated(), $actor, $request)
        ));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        abort_if($user->deleted_at !== null, 409, 'This account has already been deleted.');
        // Server-side, not just hidden buttons (2026-11-17, super-admin All Users page).
        abort_if($user->id === $actor->id, 422, 'You cannot delete your own account.');
        $user->loadMissing('roles');
        $actor->loadMissing('roles');
        abort_if(
            $user->roles->contains(fn ($r) => strtolower($r->name) === 'super_admin')
                && ! $actor->roles->contains(fn ($r) => strtolower($r->name) === 'super_admin'),
            403,
            'Only a super admin can delete a super admin account.'
        );

        $this->service->deleteUserAccount($user, $actor, $request);

        return $this->noContent();
    }
}
