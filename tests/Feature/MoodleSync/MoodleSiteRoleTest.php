<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleRoleResolver;
use App\Modules\MoodleSync\Services\MoodleSiteRoleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026-11-27: portal super_admin -> Moodle site administrator, portal admin
 * -> Moodle Manager at site level. Removing the portal role removes the
 * Moodle one; Moodle roles the portal didn't give are left alone.
 *
 * Moodle's database is stood in for by TEMPORARY mdl_* tables (see
 * MoodleSetupCheckTest).
 */
class MoodleSiteRoleTest extends TestCase
{
    use DatabaseTransactions;

    private const MANAGER = 11;

    private const SYSTEM_CONTEXT = 1;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL (temporary tables).');
        }
        config(['database.connections.moodle' => array_merge(config('database.connections.mysql'), ['prefix' => 'mdl_'])]);
        DB::purge('moodle');
        $s = Schema::connection('moodle');
        $tables = [
            'role' => fn (Blueprint $t) => [$t->string('name'), $t->string('shortname')],
            'config' => fn (Blueprint $t) => [$t->string('name'), $t->text('value')],
            'context' => fn (Blueprint $t) => [$t->integer('contextlevel'), $t->integer('instanceid')],
            'role_assignments' => fn (Blueprint $t) => [$t->integer('roleid'), $t->integer('contextid'), $t->integer('userid')],
            'course' => fn (Blueprint $t) => [$t->string('shortname')],
            'enrol' => fn (Blueprint $t) => [$t->string('enrol'), $t->integer('courseid')],
        ];
        foreach ($tables as $name => $columns) {
            $s->create($name, function (Blueprint $t) use ($columns) {
                $t->temporary();
                $t->increments('id');
                $columns($t);
            });
        }
        $m = DB::connection('moodle');
        $m->table('role')->insert(['id' => self::MANAGER, 'name' => 'Manager', 'shortname' => 'manager']);
        $m->table('config')->insert(['name' => 'siteadmins', 'value' => '2']);
        $m->table('context')->insert(['id' => self::SYSTEM_CONTEXT, 'contextlevel' => 10, 'instanceid' => 0]);
        app(MoodleRoleResolver::class)->forget();
    }

    private function user(array $roles, int $moodleUserId): User
    {
        $u = 'sr'.substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'A', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        foreach ($roles as $role) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }
        MoodleSyncUser::query()->create(['user_id' => $user->id, 'moodle_user_id' => $moodleUserId, 'moodle_username' => $u, 'moodle_role' => 'manager', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);

        return $user;
    }

    public function test_an_admin_gets_the_manager_role_at_site_level(): void
    {
        $user = $this->user(['admin'], 300);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('assignRoles')->once()->with([['roleid' => self::MANAGER, 'userid' => 300, 'contextid' => self::SYSTEM_CONTEXT]])->andReturn([]);
            $m->shouldNotReceive('callPlugin');
        });

        $this->assertSame([], app(MoodleSiteRoleService::class)->grant($user));
    }

    public function test_nothing_is_sent_when_moodle_already_has_the_role(): void
    {
        $user = $this->user(['admin'], 301);
        DB::connection('moodle')->table('role_assignments')->insert(['roleid' => self::MANAGER, 'contextid' => self::SYSTEM_CONTEXT, 'userid' => 301]);
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldNotReceive('assignRoles'));

        $this->assertSame([], app(MoodleSiteRoleService::class)->grant($user));
    }

    public function test_a_super_admin_becomes_a_moodle_site_administrator(): void
    {
        $user = $this->user(['super_admin'], 302);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('callPlugin')->once()->with(MoodleSiteRoleService::SITE_ADMIN_FUNCTION, ['userid' => 302, 'siteadmin' => 1])->andReturn(['userid' => 302, 'siteadmin' => true]);
            $m->shouldNotReceive('assignRoles');
        });

        $this->assertSame([], app(MoodleSiteRoleService::class)->grant($user));
    }

    public function test_a_missing_plugin_is_a_warning_not_an_error(): void
    {
        $user = $this->user(['super_admin'], 303);
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('callPlugin')->andThrow(new \RuntimeException('Access control exception')));

        $warnings = app(MoodleSiteRoleService::class)->grant($user);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('local_qverseportal', $warnings[0]);
    }

    public function test_taking_away_admin_takes_away_manager_but_not_from_someone_still_admin(): void
    {
        $former = $this->user([], 304);
        $still = $this->user(['admin'], 305);
        DB::connection('moodle')->table('role_assignments')->insert([
            ['roleid' => self::MANAGER, 'contextid' => self::SYSTEM_CONTEXT, 'userid' => 304],
            ['roleid' => self::MANAGER, 'contextid' => self::SYSTEM_CONTEXT, 'userid' => 305],
        ]);
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('unassignRoles')->once()
            ->with([['roleid' => self::MANAGER, 'userid' => 304, 'contextid' => self::SYSTEM_CONTEXT]])->andReturn([]));

        $service = app(MoodleSiteRoleService::class);
        $this->assertSame([], $service->revoke($former, 'admin'));
        $this->assertSame([], $service->revoke($still, 'admin'));
        $this->assertSame([], $service->revoke($former, 'tutor'), 'other roles change nothing in Moodle');
    }

    public function test_the_open_lms_button_gives_the_roles_and_reports_problems(): void
    {
        $user = $this->user(['super_admin'], 306);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('callPlugin')->andThrow(new \RuntimeException('Access control exception'));
            $m->shouldReceive('requestLoginUrl')->once()->andReturn(['loginurl' => 'https://lms.test/auth/userkey/login.php?key=k']);
        });

        $this->actingAs($user, 'api')->postJson('/api/v1/moodle-sync/sso/admin-launch')
            ->assertOk()
            ->assertJsonCount(1, 'data.roleWarnings');
    }

    private const TEACHER = 13;

    /** Moodle courses 1 (site), 20, 21, 22 (22 has no manual enrolment); course contexts 120, 121, 122. */
    private function courses(): void
    {
        $m = DB::connection('moodle');
        $m->table('course')->insert([['id' => 1, 'shortname' => 'site'], ['id' => 20, 'shortname' => 'ECO203'], ['id' => 21, 'shortname' => 'ECO101'], ['id' => 22, 'shortname' => 'SELF']]);
        $m->table('enrol')->insert([['enrol' => 'manual', 'courseid' => 1], ['enrol' => 'manual', 'courseid' => 20], ['enrol' => 'manual', 'courseid' => 21], ['enrol' => 'self', 'courseid' => 22]]);
        $m->table('context')->insert([['id' => 120, 'contextlevel' => 50, 'instanceid' => 20], ['id' => 121, 'contextlevel' => 50, 'instanceid' => 21], ['id' => 122, 'contextlevel' => 50, 'instanceid' => 22]]);
    }

    public function test_admins_are_enrolled_as_manager_in_every_course_they_are_not_yet_manager_in(): void
    {
        $this->courses();
        $user = $this->user(['admin'], 310);
        DB::connection('moodle')->table('role_assignments')->insert(['roleid' => self::MANAGER, 'contextid' => 121, 'userid' => 310]);
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('enrolUsers')->once()
            ->with([['roleid' => self::MANAGER, 'userid' => 310, 'courseid' => 20]])->andReturn([]));

        $r = app(MoodleSiteRoleService::class)->enrolInAllCourses($user);
        $this->assertSame(['enrolled' => 1, 'failed' => 0, 'warnings' => []], $r);
    }

    public function test_a_failing_course_does_not_stop_the_others(): void
    {
        $this->courses();
        $user = $this->user(['super_admin'], 311);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('enrolUsers')->with(\Mockery::on(fn ($rows) => count($rows) === 2))->andThrow(new \RuntimeException('batch'));
            $m->shouldReceive('enrolUsers')->with([['roleid' => self::MANAGER, 'userid' => 311, 'courseid' => 20]])->andReturn([]);
            $m->shouldReceive('enrolUsers')->with([['roleid' => self::MANAGER, 'userid' => 311, 'courseid' => 21]])->andThrow(new \RuntimeException('Course 21 is broken'));
        });

        $r = app(MoodleSiteRoleService::class)->enrolInAllCourses($user);
        $this->assertSame(1, $r['enrolled']);
        $this->assertSame(1, $r['failed']);
        $this->assertStringContainsString('Course 21 is broken', $r['warnings'][0]);
    }

    public function test_other_roles_are_not_enrolled(): void
    {
        $this->courses();
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldNotReceive('enrolUsers'));
        $this->assertSame(0, app(MoodleSiteRoleService::class)->enrolInAllCourses($this->user(['tutor'], 312))['enrolled']);
    }

    public function test_a_former_admin_leaves_manager_courses_but_keeps_courses_they_teach(): void
    {
        $this->courses();
        $former = $this->user(['tutor'], 313);
        DB::connection('moodle')->table('role_assignments')->insert([
            ['roleid' => self::MANAGER, 'contextid' => 120, 'userid' => 313],
            ['roleid' => self::TEACHER, 'contextid' => 120, 'userid' => 313],
            ['roleid' => self::MANAGER, 'contextid' => 121, 'userid' => 313],
        ]);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('unassignRoles')->once()->with([['roleid' => self::MANAGER, 'userid' => 313, 'contextid' => 120]])->andReturn([]);
            $m->shouldReceive('unenrolUsers')->once()->with([['userid' => 313, 'courseid' => 21]])->andReturn([]);
        });

        $this->assertSame([], app(MoodleSiteRoleService::class)->revoke($former, 'admin'));
    }
}
