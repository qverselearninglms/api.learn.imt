<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-27: logging out of Moodle signs out of the portal when
 * auth_userkey's Logout redirect URL is the portal's sign-out page. The
 * super admin sees it on the Moodle login page panel and can set it.
 */
class MoodleLogoutRedirectTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $role): User
    {
        $u = 'lr'.substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'A', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function moodle(string $logoutRedirect, ?callable $expectSet = null): void
    {
        config(['moodle.base_url' => 'https://lms.test', 'app.frontend_url' => 'https://portal.test']);
        $this->mock(MoodleApiClient::class, function ($m) use ($logoutRedirect, $expectSet) {
            $m->shouldReceive('hasFunction')->andReturnTrue();
            $m->shouldReceive('callPlugin')->with('local_qverseportal_get_login_settings', [])
                ->andReturn(['alternateloginurl' => 'https://portal.test/auth/signin', 'portalsigninurl' => 'https://portal.test/auth/signin', 'logoutredirecturl' => $logoutRedirect, 'wwwroot' => 'https://lms.test']);
            if ($expectSet !== null) {
                $expectSet($m);
            }
        });
    }

    public function test_the_panel_says_whether_moodle_logout_signs_out_of_the_portal(): void
    {
        $this->moodle('');
        $this->actingAs($this->user('super_admin'), 'api')->getJson('/api/v1/moodle-sync/login-page')->assertOk()
            ->assertJsonPath('data.logoutRedirectUrl', null)
            ->assertJsonPath('data.recommendedLogoutRedirectUrl', 'https://portal.test/auth/signout')
            ->assertJsonPath('data.logoutRedirectOk', false);
    }

    public function test_the_super_admin_sets_it_without_touching_the_alternate_login_url(): void
    {
        $this->moodle('', fn ($m) => $m->shouldReceive('callPlugin')->once()->with('local_qverseportal_set_login_settings', [
            'alternateloginurl' => 'https://portal.test/auth/signin',
            'portalsigninurl' => 'https://portal.test/auth/signin',
            'logoutredirecturl' => 'https://portal.test/auth/signout',
        ])->andReturn([]));

        $this->actingAs($this->user('super_admin'), 'api')
            ->putJson('/api/v1/moodle-sync/login-page/logout-redirect', ['logoutRedirectUrl' => 'https://portal.test/auth/signout'])
            ->assertOk();
    }

    public function test_only_a_super_admin_sets_it_and_only_to_an_address(): void
    {
        $this->moodle('https://portal.test/auth/signout');
        $this->actingAs($this->user('admin'), 'api')
            ->putJson('/api/v1/moodle-sync/login-page/logout-redirect', ['logoutRedirectUrl' => 'https://portal.test/auth/signout'])
            ->assertForbidden();
        $this->actingAs($this->user('super_admin'), 'api')
            ->putJson('/api/v1/moodle-sync/login-page/logout-redirect', ['logoutRedirectUrl' => 'javascript:alert(1)'])
            ->assertUnprocessable();
    }
}
