<?php

namespace Tests\Feature\User;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-03: accounts created with a system-generated password
 * (must_reset_password = true) must change it before using the portal.
 * Enforced server-side by App\Http\Middleware\EnsurePasswordChanged.
 */
class ForcedPasswordChangeTest extends TestCase
{
    use DatabaseTransactions;

    private const TEMP_PASSWORD = 'Temp-Pass-123!';

    private function invitedAdmin(bool $mustReset = true): User
    {
        $u = 'FPC' . substr(md5(uniqid('', true)), 0, 10);
        $user = User::query()->create([
            'email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => $u,
            'password_hash' => bcrypt(self::TEMP_PASSWORD), 'is_active' => true,
        ]);
        $user->forceFill(['must_reset_password' => $mustReset])->save();
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $user->email, 'password' => self::TEMP_PASSWORD])
            ->assertOk()
            ->assertJsonPath('mustResetPassword', $user->must_reset_password)
            ->json('accessToken');
    }

    public function test_flagged_user_is_blocked_from_the_portal_until_password_is_changed(): void
    {
        $token = $this->login($this->invitedAdmin());

        $this->withToken($token)->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        // Admin-only endpoints under /auth are blocked too, not just other modules.
        $this->withToken($token)->getJson('/api/v1/auth/roles')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_flagged_user_can_still_reach_me_so_the_frontend_can_redirect(): void
    {
        $token = $this->login($this->invitedAdmin());

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('mustResetPassword', true);
    }

    public function test_new_password_must_differ_from_the_temporary_one(): void
    {
        $token = $this->login($this->invitedAdmin());

        $this->withToken($token)->postJson('/api/v1/auth/change-password', [
            'currentPassword' => self::TEMP_PASSWORD,
            'newPassword' => self::TEMP_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('newPassword');
    }

    public function test_changing_password_unlocks_the_portal_with_the_same_token(): void
    {
        $user = $this->invitedAdmin();
        $token = $this->login($user);

        $this->withToken($token)->postJson('/api/v1/auth/change-password', [
            'currentPassword' => self::TEMP_PASSWORD,
            'newPassword' => 'My-Own-Strong-Pass-456',
        ])->assertOk();

        self::assertFalse((bool) $user->fresh()->must_reset_password);

        $this->withToken($token)->getJson('/api/v1/users')->assertOk();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertJsonPath('mustResetPassword', false);
    }

    public function test_account_created_by_an_admin_gets_an_invitation_link_not_a_password(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $adminToken = $this->login($this->invitedAdmin(false));
        $u = 'FPN' . substr(md5(uniqid('', true)), 0, 10);

        $this->withToken($adminToken)->postJson('/api/v1/auth/users', [
            'email' => "$u@test.local", 'username' => $u, 'password' => self::TEMP_PASSWORD,
            'roleIds' => [Role::query()->where('name', 'applicant')->value('id')],
        ])->assertCreated()->assertJsonPath('data.mustResetPassword', true)->assertJsonPath('data.invitationSent', true);

        $this->assertTrue((bool) User::query()->where('email', "$u@test.local")->value('must_reset_password'));
        // A password typed by the admin is not usable: the person sets their own through the link.
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => "$u@test.local", 'password' => self::TEMP_PASSWORD])->assertUnauthorized();
    }

    public function test_users_without_the_flag_are_unaffected(): void
    {
        $token = $this->login($this->invitedAdmin(mustReset: false));

        $this->withToken($token)->getJson('/api/v1/users')->assertOk();
    }
}
