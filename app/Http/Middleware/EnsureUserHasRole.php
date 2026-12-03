<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level RBAC gate — auth_README.md marks several endpoints "Admin" (roles,
 * permissions, role-permission and user-role assignment CRUD), but `auth:api`
 * only proves identity, not role. This enforces the "Admin" column via the same
 * User::hasAnyRole() check RegistrationController::createByAdmin() already uses.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_if($user === null, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole($roles), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $next($request);
    }
}
