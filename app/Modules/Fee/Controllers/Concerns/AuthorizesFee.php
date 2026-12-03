<?php

namespace App\Modules\Fee\Controllers\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait AuthorizesFee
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
     * Same as requireAdmin(), but also lets through anyone holding the given
     * permission — e.g. BURSARY/DEAN/DIRECTOR on the finance report
     * endpoints, whose own Permission catalog entries already claim
     * `financial-summary.view` gates them, but which requireAdmin()'s plain
     * role check never actually consulted (see the BURSARY/DIRECTOR 403 bug
     * report, 2026-09-12).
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

    /** Switching the active payment gateway affects every payment school-wide - deliberately narrower than requireAdmin(). */
    private function requireSuperAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole('super_admin'), Response::HTTP_FORBIDDEN, 'Only a super admin may perform this action.');

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /**
     * B18 (2026-09-25/found 2026-10-02) — same bug class as
     * requireAdminOrPermission()'s own docblock: BURSARY holds
     * fee-management.view/manage/waive (more than plain ADMIN on this
     * module) but GET /fees/invoices only ever checked hasAnyRole(['admin',
     * 'staff']) by name, so BURSARY/DIRECTOR/DEAN 403'd despite holding the
     * exact permission their own catalog entry grants for this. Kept
     * additive to requireStaff() — 'staff' doesn't hold fee-management.view
     * in the live catalog, so this can't just become
     * requireAdminOrPermission() without silently locking plain staff out.
     */
    private function requireStaffOrPermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->hasPermission($permission),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }

    private function requireAdminOrOwner(Request $request, int $ownerUserId): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');

        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->id === $ownerUserId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }
}
