<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Requests\ChangePasswordRequest;
use App\Modules\Auth\Requests\ForgotPasswordRequest;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Requests\RefreshTokenRequest;
use App\Modules\Auth\Requests\ResetPasswordRequest;
use App\Modules\Auth\Services\AuthTokenService;
use App\Modules\Audit\Services\AuditService;
use App\Modules\User\Services\PaidApplicantConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthTokenService $tokens,
        private readonly AuditService $audit,
    ) {
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $identifier = $request->identifier();

        /** @var User|null $user */
        $user = User::query()
            ->where('email', $identifier)
            ->orWhere('username', $identifier)
            ->with('roles')
            ->first();

        // Same error for unknown user vs wrong password — avoids account enumeration
        // (auth_workflow.md "Security notes").
        if (!$user instanceof User || !Hash::check($request->validated('password'), $user->password_hash ?? '')) {
            Log::warning('Failed login attempt', ['identifier' => $identifier, 'ip' => $request->ip()]);
            abort(Response::HTTP_UNAUTHORIZED, 'Invalid credentials.');
        }

        abort_if(!$user->is_active, Response::HTTP_FORBIDDEN, 'User account is inactive.');

        $user->forceFill(['last_login_at' => now()])->save();

        // 2026-11-26: an applicant who has paid acceptance and tuition becomes
        // a student here, so they land on the student dashboard.
        if (app(PaidApplicantConverter::class)->convertIfEligible($user) !== null) {
            $user->load('roles');
        }

        $tokenPair = $this->tokens->issueTokenPair($user);

        $this->audit->log(['userId' => $user->id, 'action' => 'LOGIN', 'entityType' => 'User', 'entityId' => $user->id]);
        Log::info('User logged in', ['userId' => $user->id, 'email' => $user->email]);

        return response()->json([
            'accessToken' => $tokenPair['token'],
            'refreshToken' => $tokenPair['refreshToken'],
            'mustResetPassword' => (bool) $user->must_reset_password,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'username' => $user->username,
                'firstName' => $user->first_name,
                'lastName' => $user->last_name,
                'roles' => $user->roles->pluck('name')->values()->all(),
                'majorProgramScope' => $user->majorProgramScope(),
                'leads' => $user->leads(),
            ],
        ]);
    }

    /**
     * tutor_onboarding_workflow.md §2-3. Distinct from resetPassword()
     * (the unauthenticated "Forgot Password" flow) — this is for an
     * already-logged-in user, typically completing the forced
     * first-login password change after a system-generated password
     * (bulk import, resend-invite).
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->tokens->changePassword($user, $request->validated('currentPassword'), $request->validated('newPassword'));

        $this->audit->log(['userId' => $user->id, 'action' => 'CHANGE_PASSWORD', 'entityType' => 'User', 'entityId' => $user->id]);
        Log::info('User changed their own password', ['userId' => $user->id]);

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function logout(Request $request): JsonResponse
    {
        if (is_string($request->input('refreshToken'))) {
            $this->tokens->revokeRefreshToken($request->input('refreshToken'));
        }

        if (is_string($request->bearerToken())) {
            $this->tokens->revokeAccessToken($request->bearerToken());
        }

        /** @var User $user */
        $user = $request->user();
        $this->audit->log(['userId' => $user->id, 'action' => 'LOGOUT', 'entityType' => 'User', 'entityId' => $user->id]);

        // Single sign-out (2026-11-19): someone with a Moodle account is sent
        // through Moodle's userkey logout, which ends the LMS session and
        // comes back to the portal sign-in page.
        // 2026-11-26: the plugin reads `return` as PARAM_LOCALURL, so the
        // portal's own address (another site) was emptied and Moodle ended on
        // a 404 at /auth/userkey/. It now returns to Moodle's login page, which
        // Moodle's "Alternate login URL" (set to the portal sign-in page)
        // passes straight back to the portal. With the local_qverseportal
        // plugin set up, its return.php forwards to the portal instead, so
        // logout works even after the Alternate login URL is removed.
        $moodle = rtrim((string) config('moodle.base_url'), '/');
        $hasLms = $moodle !== '' && \App\Models\MoodleSync\MoodleSyncUser::query()->where('user_id', $user->id)->whereNotNull('moodle_user_id')->exists();
        $lmsLogoutUrl = $hasLms
            ? $moodle . '/auth/userkey/logout.php?return=' . urlencode(app(\App\Modules\MoodleSync\Services\MoodleLoginPageService::class)->logoutReturnPath())
            : null;

        return response()->json([
            'lmsLogoutUrl' => $lmsLogoutUrl,
            'message' => 'Logged out successfully.',
        ]);
    }

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        $pair = $this->tokens->refresh($request->validated('refreshToken'));

        return response()->json([
            'accessToken' => $pair['token'],
            'refreshToken' => $pair['refreshToken'],
        ]);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $token = $this->tokens->requestPasswordReset($request->validated('email'));

        $response = [
            'message' => 'Password reset link sent if the email exists.',
        ];

        // No outbound mail transport is wired up yet (Notification module not built —
        // see PROJECT_TRACKER.md). Surface the token in non-production responses only,
        // so this flow is testable end-to-end via Bruno until real email delivery exists.
        if ($token !== null && ! app()->isProduction()) {
            $response['devResetToken'] = $token;
        }

        return response()->json($response);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $user = $this->tokens->resetPassword($request->validated('token'), $request->validated('newPassword'));

        // The email lets the sign-in page fill it in for an invited user.
        return response()->json([
            'message' => 'Password reset successful.',
            'email' => $user->email,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Already signed in when they finished paying: same check as login (2026-11-26).
        if (app(PaidApplicantConverter::class)->convertIfEligible($user) !== null) {
            $user->unsetRelation('roles');
        }
        $user->loadMissing('roles.permissions');

        $permissions = $user->roles
            ->flatMap(fn($role) => $role->permissions)
            ->pluck('name')
            ->unique()
            ->values()
            ->all();

        return response()->json([
            'id' => $user->id,
            'email' => $user->email,
            'username' => $user->username,
            'firstName' => $user->first_name,
            'middleName' => $user->middle_name,
            'lastName' => $user->last_name,
            'phoneNumber' => $user->phone_number,
            'avatar' => $user->avatar,
            'isActive' => $user->is_active,
            'isVerified' => $user->is_verified,
            'mustResetPassword' => (bool) $user->must_reset_password,
            'lastLoginAt' => optional($user->last_login_at)?->toISOString(),
            'roles' => $user->roles->map(fn($role) => ['id' => $role->id, 'name' => $role->name])->values()->all(),
            'permissions' => $permissions,
            'majorProgramScope' => $user->majorProgramScope(),
            'leads' => $user->leads(),
        ]);
    }
}
