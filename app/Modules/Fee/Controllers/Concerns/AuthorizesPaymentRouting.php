<?php

namespace App\Modules\Fee\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Payment routing (proposal, 2026-09-29) §6 permission gates. */
trait AuthorizesPaymentRouting
{
    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** User::hasPermission() already implies super_admin — no separate role check needed. */
    private function requirePermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless($user->hasPermission($permission), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
