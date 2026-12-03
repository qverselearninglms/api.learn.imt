<?php

namespace App\Modules\MoodleSync\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait AuthorizesMoodleSync
{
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

    /**
     * Same as requireAdmin(), but also lets through anyone holding the
     * given permission — used by Reconcile (moodle-sync.pull, per
     * API_CONTRACTS.md §3: "reuses the existing moodle-sync.pull
     * permission — it's a safer pull") and Reset (the new
     * moodle-sync.reset permission).
     */
    private function requireAdminOrPermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless(
            $user->hasAnyRole('admin') || $user->hasPermission($permission),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }
}
