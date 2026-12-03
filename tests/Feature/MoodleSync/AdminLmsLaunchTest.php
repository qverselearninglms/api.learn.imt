<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-27: the admin and super admin floating "Open LMS" button signs
 * them in to Moodle on their own account (POST /moodle-sync/sso/admin-launch).
 */
class AdminLmsLaunchTest extends TestCase
{
    use DatabaseTransactions;

    private function user(?string $role): User
    {
        $u = 'lms'.substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'A', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user;
    }

    public function test_a_linked_admin_gets_a_login_link_to_the_moodle_dashboard(): void
    {
        $admin = $this->user('admin');
        MoodleSyncUser::query()->create(['user_id' => $admin->id, 'moodle_user_id' => 55, 'moodle_username' => 'a', 'moodle_role' => 'manager', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $this->mock(MoodleApiClient::class, function ($m) use ($admin) {
            $m->shouldNotReceive('createUsers');
            $m->shouldReceive('requestLoginUrl')->once()->with(['idnumber' => (string) $admin->id, 'email' => $admin->email])
                ->andReturn(['loginurl' => 'https://lms.test/auth/userkey/login.php?key=abc']);
        });

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')
            ->assertOk()
            ->assertJsonPath('data.redirectUrl', 'https://lms.test/auth/userkey/login.php?key=abc&wantsurl='.urlencode('/my/'));
    }

    public function test_an_unlinked_super_admin_is_given_a_moodle_account_first(): void
    {
        $admin = $this->user('super_admin');
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('getUsersByField')->andReturn([]);
            $m->shouldReceive('createUsers')->once()->andReturn([['id' => 77, 'username' => 'x']]);
            $m->shouldReceive('requestLoginUrl')->once()->andReturn(['loginurl' => 'https://lms.test/auth/userkey/login.php?key=k']);
        });

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')->assertOk();
        $this->assertSame(77, (int) MoodleSyncUser::query()->where('user_id', $admin->id)->value('moodle_user_id'));
    }

    public function test_a_failed_account_setup_is_a_409_with_the_reason(): void
    {
        $admin = $this->user('admin');
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('getUsersByField')->andThrow(new \RuntimeException('Moodle is down'));
            $m->shouldNotReceive('requestLoginUrl');
        });

        $message = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')
            ->assertStatus(409)
            ->json('message');
        $this->assertStringStartsWith('Your LMS account could not be set up', $message);
    }

    public function test_others_are_refused(): void
    {
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldNotReceive('requestLoginUrl'));
        $this->actingAs($this->user(null), 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')->assertForbidden();
    }

    /** 2026-12-03: a linked LMS account with the wrong ID number is corrected, and the key asked for again. */
    public function test_a_refused_key_is_retried_after_correcting_the_id_number(): void
    {
        $admin = $this->user('admin');
        MoodleSyncUser::query()->create(['user_id' => $admin->id, 'moodle_user_id' => 55, 'moodle_username' => 'a', 'moodle_role' => 'manager', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $calls = 0;
        $this->mock(MoodleApiClient::class, function ($m) use ($admin, &$calls) {
            $m->shouldReceive('requestLoginUrl')->twice()->andReturnUsing(function () use (&$calls) {
                if ($calls++ === 0) {
                    throw new \RuntimeException('Invalid parameter value detected');
                }

                return ['loginurl' => 'https://lms.test/auth/userkey/login.php?key=ok'];
            });
            $m->shouldReceive('getUsersByField')->with('id', [55])->andReturn([['id' => 55, 'username' => 'a', 'idnumber' => '999999', 'suspended' => false]]);
            $m->shouldReceive('getUsersByField')->with('idnumber', [(string) $admin->id])->andReturn([]);
            $m->shouldReceive('updateUsers')->once()->with([['id' => 55, 'idnumber' => (string) $admin->id]])->andReturn([]);
        });

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')->assertOk()
            ->assertJsonPath('data.redirectUrl', 'https://lms.test/auth/userkey/login.php?key=ok&wantsurl='.urlencode('/my/'));
    }

    public function test_a_suspended_lms_account_is_not_changed_and_the_launch_fails(): void
    {
        $admin = $this->user('admin');
        MoodleSyncUser::query()->create(['user_id' => $admin->id, 'moodle_user_id' => 56, 'moodle_username' => 'b', 'moodle_role' => 'manager', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('requestLoginUrl')->once()->andThrow(new \RuntimeException('User is suspended'));
            $m->shouldReceive('getUsersByField')->with('id', [56])->andReturn([['id' => 56, 'username' => 'b', 'idnumber' => '1', 'suspended' => true]]);
            $m->shouldNotReceive('updateUsers');
        });

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')->assertStatus(502);
    }
}
