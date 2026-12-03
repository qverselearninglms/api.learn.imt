<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forced first-login password change, enforced server-side (2026-11-03).
 *
 * Accounts created with a system-generated password (staff/lecturer
 * invites, bulk imports, resend-invite) carry users.must_reset_password =
 * true. Login and GET /auth/me already return it as `mustResetPassword` so
 * the frontend can redirect to its change-password screen — but until this
 * middleware the API itself never checked it, so the temporary password
 * emailed to the user worked as a permanent one.
 *
 * While the flag is set, only the endpoints needed to complete the change
 * (or leave) are reachable; everything else returns 403 with
 * code PASSWORD_CHANGE_REQUIRED. AuthTokenService::changePassword() clears
 * the flag, after which the same access token works normally.
 *
 * Registered in the `api` middleware group (app/Http/Kernel.php), so it
 * covers every API route. It resolves the user itself via the `api` guard
 * rather than relying on auth:api having run first; unauthenticated
 * requests pass straight through, and auth:api still rejects them where
 * required.
 */
class EnsurePasswordChanged
{
    /** Paths a flagged user may still call (relative to the app root). */
    private const ALLOWED_PATHS = [
        'api/v1/auth/login',
        'api/v1/auth/refresh',
        'api/v1/auth/me',
        'api/v1/auth/logout',
        'api/v1/auth/change-password',
        'api/v1/auth/forgot-password',
        'api/v1/auth/reset-password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::ALLOWED_PATHS)) {
            return $next($request);
        }

        /** @var User|null $user */
        $user = Auth::guard('api')->user();

        if ($user !== null && $user->must_reset_password) {
            return response()->json([
                'message' => 'You must change your temporary password before continuing.',
                'code' => 'PASSWORD_CHANGE_REQUIRED',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
