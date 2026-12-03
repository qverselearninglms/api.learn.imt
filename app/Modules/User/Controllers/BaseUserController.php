<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Symfony\Component\HttpFoundation\Response;

abstract class BaseUserController extends Controller
{
    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user->loadMissing('roles');
    }

    protected function requireRoles(User $actor, array $roles): void
    {
        abort_unless($actor->hasAnyRole($roles), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');
    }

    /**
     * Same as requireRoles(), but also lets through anyone holding the given
     * permission — e.g. DIRECTOR on /users/stats, /users/students,
     * /users/lecturers, whose own Permission catalog entries already claim
     * users.view/students.view/tutors.view gate them, but which
     * requireRoles()'s plain role check never actually consulted (see the
     * BURSARY/DIRECTOR 403 bug report, 2026-09-12).
     */
    protected function requireRolesOrPermission(User $actor, array $roles, string $permission): void
    {
        abort_unless(
            $actor->hasAnyRole($roles) || $actor->hasPermission($permission),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );
    }

    protected function requireSelfOrRoles(User $actor, int $ownerUserId, array $roles): void
    {
        abort_unless(
            $actor->id === $ownerUserId || $actor->hasAnyRole($roles),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );
    }

    protected function paginatedResponse(LengthAwarePaginator $paginator, string $resourceClass): JsonResponse
    {
        $items = [];

        foreach ($paginator->items() as $item) {
            $items[] = $resourceClass::make($item)->resolve();
        }

        return response()->json([
            'data' => $items,
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
            ],
        ]);
    }

    protected function resourceResponse(JsonResource $resource, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json(['data' => $resource->resolve()], $status);
    }

    protected function noContent(): JsonResponse
    {
        return response()->json(status: Response::HTTP_NO_CONTENT);
    }
}
