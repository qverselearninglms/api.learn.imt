<?php

namespace App\Modules\Auth\Services;

use App\Models\Auth\PasswordReset;
use App\Models\Auth\RefreshToken;
use App\Models\Auth\RevokedAccessToken;
use App\Models\User;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AuthTokenService
{
    private const ACCESS_TOKEN_TTL_MINUTES = 15;
    private const REFRESH_TOKEN_TTL_DAYS = 7;
    private const PASSWORD_RESET_TTL_HOURS = 1;

    /** How long an invitation's "set your password" link works. */
    public const PASSWORD_SETUP_TTL_DAYS = 7;

    public function __construct(
        private readonly JwtService $jwt,
        private readonly NotificationService $notification,
    ) {
    }

    /**
     * Issue a JWT access token + a JWT refresh token (DB-backed for revocation) for the user.
     * Claim shapes match auth_workflow.md §5 exactly.
     *
     * @return array{token: string, tokenType: string, refreshToken: string}
     */
    public function issueTokenPair(User $user): array
    {
        $user->loadMissing('roles');

        $accessToken = $this->jwt->encode([
            'sub' => $user->id,
            'jti' => (string) Str::uuid(),
            'email' => $user->email,
            'username' => $user->username,
            'roles' => $user->roles->pluck('name')->values()->all(),
        ], self::ACCESS_TOKEN_TTL_MINUTES * 60);

        return [
            'token' => $accessToken,
            'tokenType' => 'Bearer',
            'refreshToken' => $this->issueRefreshToken($user),
        ];
    }

    /**
     * Verify + rotate a refresh token, returning a fresh token pair.
     *
     * @return array{token: string, tokenType: string, refreshToken: string}
     */
    public function refresh(string $plainRefreshToken): array
    {
        try {
            $claims = $this->jwt->decode($plainRefreshToken);
        } catch (RuntimeException) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Refresh token is invalid or has expired.');
        }

        /** @var RefreshToken|null $record */
        $record = RefreshToken::query()->find($claims['tokenId'] ?? null);

        if (! $record instanceof RefreshToken || $record->token !== $plainRefreshToken || $record->is_revoked) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Refresh token is invalid or has been revoked.');
        }

        if ($record->expires_at->isPast()) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Refresh token has expired.');
        }

        /** @var User|null $user */
        $user = User::query()->find($record->user_id);

        if (! $user instanceof User) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Refresh token is invalid or has been revoked.');
        }

        $record->update(['is_revoked' => true]);

        return $this->issueTokenPair($user);
    }

    public function revokeAllForUser(int $userId): void
    {
        RefreshToken::query()
            ->where('user_id', $userId)
            ->where('is_revoked', false)
            ->update(['is_revoked' => true]);
    }

    public function revokeRefreshToken(string $plainRefreshToken): void
    {
        RefreshToken::query()
            ->where('token', $plainRefreshToken)
            ->update(['is_revoked' => true]);
    }

    /**
     * Deny-list the given access token's jti so it's rejected by the `jwt` guard
     * (see AuthServiceProvider::boot()) even though its exp claim hasn't passed yet.
     */
    public function revokeAccessToken(string $plainAccessToken): void
    {
        try {
            $claims = $this->jwt->decode($plainAccessToken);
        } catch (RuntimeException) {
            return;
        }

        if (!isset($claims['jti'], $claims['exp'])) {
            return;
        }

        // Opportunistic prune keeps this table bounded by ACCESS_TOKEN_TTL_MINUTES
        // instead of needing a separate scheduled cleanup command.
        RevokedAccessToken::where('expires_at', '<', now())->delete();

        RevokedAccessToken::query()->firstOrCreate(
            ['jti' => $claims['jti']],
            ['expires_at' => Carbon::createFromTimestamp((int) $claims['exp'])],
        );
    }

    public function isAccessTokenRevoked(string $jti): bool
    {
        return RevokedAccessToken::query()->where('jti', $jti)->exists();
    }

    /**
     * Create a password reset record for the given email, if the user exists.
     * Always safe to call for unknown emails (caller returns a generic message either way).
     */
    public function requestPasswordReset(string $email): ?string
    {
        // Case and stray spaces don't matter (2026-12-03): "Name@Gmail.com " is the same address.
        /** @var User|null $user */
        $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->whereNull('deleted_at')->first();

        if (! $user instanceof User) {
            return null;
        }

        $token = (string) Str::uuid();

        PasswordReset::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addHours(self::PASSWORD_RESET_TTL_HOURS),
        ]);

        // The email with the link (2026-12-03): until now the token was made
        // but never sent, so "forgot password" never reached anyone. Sent
        // directly, not through the notifications table, so the link isn't
        // stored where staff can read it.
        $url = rtrim((string) config('app.frontend_url'), '/').'/auth/reset-password?token='.urlencode($token);
        try {
            \Illuminate\Support\Facades\Mail::to($user->email)->send(new \App\Modules\Auth\Mail\PasswordResetLinkMail(
                trim($user->first_name.' '.$user->last_name), $url, self::PASSWORD_RESET_TTL_HOURS
            ));
        } catch (Throwable $e) {
            Log::warning('Password reset email failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
            app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
                'email-failed|'.get_class($e).'|'.mb_substr($e->getMessage(), 0, 120),
                'Email could not be sent',
                "A password reset email to user #{$user->id} could not be sent.\nError: ".mb_substr($e->getMessage(), 0, 500)."\nCheck the mail settings (php artisan mail:check).",
                ['super_admin'],
            );
        }

        try {
            $this->notification->send([
                'userId' => $user->id,
                'channel' => 'IN_APP',
                'subject' => 'Password Reset Requested',
                'body' => 'A password reset was requested for your account. If this wasn\'t you, please contact support.',
            ], $user);
        } catch (Throwable $e) {
            // Must not block the reset token from being generated/returned — the
            // token is already persisted above regardless of notification outcome.
            Log::warning('Password reset notification failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
        }

        return $token;
    }

    /**
     * Invitation link (2026-11-12): a new account gets no usable password.
     * Instead it gets a single-use token, emailed as a link to the frontend's
     * /auth/set-password page, which completes through resetPassword() below.
     * Earlier unused links for the same person stop working.
     */
    public function createPasswordSetupToken(User $user): string
    {
        PasswordReset::query()->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);

        $token = (string) Str::uuid();
        PasswordReset::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDays(self::PASSWORD_SETUP_TTL_DAYS),
        ]);

        return $token;
    }

    public function passwordSetupUrl(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/auth/set-password?token=' . urlencode($token);
    }

    /** Sets the password from a reset or invitation link. Returns the account, so the caller can tell the user which email to sign in with. */
    public function resetPassword(string $token, string $newPassword): User
    {
        /** @var PasswordReset|null $record */
        $record = PasswordReset::query()->where('token', $token)->first();

        if (! $record instanceof PasswordReset) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'Reset token is invalid.');
        }

        if ($record->used_at !== null) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'Reset token has already been used.');
        }

        if ($record->expires_at->isPast()) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'Reset token has expired.');
        }

        /** @var User|null $user */
        $user = User::query()->find($record->user_id);

        if (! $user instanceof User) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'Reset token is invalid.');
        }

        // The user chose this password themselves (via the emailed reset
        // link), so it is no longer a temporary one.
        $user->forceFill(['password_hash' => Hash::make($newPassword), 'must_reset_password' => false])->save();
        $record->forceFill(['used_at' => now()])->save();
        $this->revokeAllForUser($user->id);

        return $user;
    }

    /**
     * tutor_onboarding_workflow.md. Distinct from resetPassword()
     * above, which is the unauthenticated, token-based "Forgot Password"
     * flow — this is for an already-logged-in user (typically using a
     * system-generated temporary password) who wants to set their own
     * directly. Clears must_reset_password so the frontend's forced
     * redirect stops firing. Revokes every refresh token for this user
     * (same as resetPassword() and resend-invite) rather than trying to
     * carve out "except the current session" — the current ACCESS token
     * (separate from refresh tokens) keeps working until its own 15-minute
     * expiry either way, so this doesn't log the user out immediately.
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (! Hash::check($currentPassword, $user->password_hash ?? '')) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'Current password is incorrect.');
        }

        $user->forceFill([
            'password_hash' => Hash::make($newPassword),
            'must_reset_password' => false,
        ])->save();

        $this->revokeAllForUser($user->id);
    }

    private function issueRefreshToken(User $user): string
    {
        /** @var RefreshToken $record */
        $record = RefreshToken::query()->create([
            'user_id' => $user->id,
            'token' => '',
            'expires_at' => now()->addDays(self::REFRESH_TOKEN_TTL_DAYS),
            'is_revoked' => false,
            'created_at' => now(),
        ]);

        $token = $this->jwt->encode([
            'sub' => $user->id,
            'tokenId' => $record->id,
        ], self::REFRESH_TOKEN_TTL_DAYS * 86400);

        $record->update(['token' => $token]);

        return $token;
    }
}
