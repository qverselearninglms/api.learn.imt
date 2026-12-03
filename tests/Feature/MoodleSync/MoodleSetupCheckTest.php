<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleRoleResolver;
use App\Modules\MoodleSync\Services\MoodleSetupCheckService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026-11-25: every student enrolment failed with "You don't have the
 * permission to assign this role (5)". Role ids are now looked up in Moodle,
 * the setup check says what Moodle is missing, and a person's Moodle
 * accounts can be checked and relinked.
 *
 * Moodle's database is stood in for by TEMPORARY mdl_* tables on a
 * "moodle" connection to the test database: they vanish with the
 * connection and don't commit the test's transaction.
 */
class MoodleSetupCheckTest extends TestCase
{
    use DatabaseTransactions;

    private const WS_USER = 7;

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
            'role_allow_assign' => fn (Blueprint $t) => [$t->integer('roleid'), $t->integer('allowassign')],
            'role_capabilities' => fn (Blueprint $t) => [$t->integer('contextid'), $t->integer('roleid'), $t->string('capability'), $t->integer('permission')],
            'user' => fn (Blueprint $t) => [$t->string('username'), $t->string('email'), $t->string('idnumber')->default(''), $t->string('auth')->default('manual'),
                $t->string('firstname')->default(''), $t->string('lastname')->default(''), $t->boolean('deleted')->default(false), $t->boolean('suspended')->default(false), $t->integer('lastaccess')->default(0)],
            'user_enrolments' => fn (Blueprint $t) => [$t->integer('userid'), $t->integer('enrolid')],
        ];
        foreach ($tables as $name => $columns) {
            $s->create($name, function (Blueprint $t) use ($columns) {
                $t->temporary();
                $t->increments('id');
                $columns($t);
            });
        }
        $m = DB::connection('moodle');
        // Roles NOT on Moodle's default ids: the old fixed 5/3/4 would be wrong here.
        $m->table('role')->insert([
            ['id' => 11, 'name' => 'Manager', 'shortname' => 'manager'],
            ['id' => 13, 'name' => 'Teacher', 'shortname' => 'editingteacher'],
            ['id' => 14, 'name' => 'Non-editing teacher', 'shortname' => 'teacher'],
            ['id' => 15, 'name' => 'Student', 'shortname' => 'student'],
        ]);
        $m->table('config')->insert([['name' => 'siteadmins', 'value' => '2'], ['name' => 'enrol_plugins_enabled', 'value' => 'manual,guest'], ['name' => 'release', 'value' => '4.5']]);
        $m->table('context')->insert(['id' => 1, 'contextlevel' => 10, 'instanceid' => 0]);
        app(MoodleRoleResolver::class)->forget();
    }

    private function siteInfo(): void
    {
        $functions = array_map(fn ($f) => ['name' => $f], MoodleSetupCheckService::REQUIRED_FUNCTIONS);
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('getSiteInfo')->andReturn(['userid' => self::WS_USER, 'username' => 'portal_ws', 'fullname' => 'Portal', 'sitename' => 'ESUT LMS', 'siteurl' => 'https://lms.test', 'functions' => $functions]));
    }

    private function admin(string $tag): User
    {
        $u = 'ms'.substr(md5(uniqid('', true)), 0, 8).$tag;
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'A', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    private function checkStatus(array $data, string $key): string
    {
        return collect($data['checks'])->firstWhere('key', $key)['status'];
    }

    public function test_role_ids_come_from_moodle_not_fixed_numbers(): void
    {
        $roles = app(MoodleRoleResolver::class);
        $this->assertSame(15, $roles->student());
        $this->assertSame(13, $roles->editingTeacher());
        $this->assertSame(14, $roles->teacher());

        // A role Moodle doesn't have falls back to the configured id.
        DB::connection('moodle')->table('role')->where('shortname', 'student')->delete();
        $roles->forget();
        $this->assertSame((int) config('moodle.roles.student'), $roles->student());
    }

    public function test_the_setup_check_finds_the_account_that_cannot_enrol_students_then_passes_once_it_is_a_manager(): void
    {
        $this->siteInfo();
        $admin = $this->admin('a');

        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/setup-check')->assertOk()->json('data');
        $this->assertSame(self::WS_USER, $data['account']['moodleUserId']);
        $this->assertSame('OK', $this->checkStatus($data, 'roles'));
        $this->assertSame('FAIL', $this->checkStatus($data, 'assign_student'));
        $this->assertStringContainsString('Site administrators', collect($data['checks'])->firstWhere('key', 'assign_student')['fix']);
        $this->assertSame('OK', $this->checkStatus($data, 'manual_enrol'));
        $this->assertSame('OK', $this->checkStatus($data, 'functions'));
        $this->assertFalse($data['ok']);

        // Made a Manager that may assign Student and Teacher.
        $m = DB::connection('moodle');
        $m->table('role_assignments')->insert(['roleid' => 11, 'contextid' => 1, 'userid' => self::WS_USER]);
        $m->table('role_allow_assign')->insert([['roleid' => 11, 'allowassign' => 15], ['roleid' => 11, 'allowassign' => 13]]);
        $m->table('role_capabilities')->insert([['contextid' => 1, 'roleid' => 11, 'capability' => 'moodle/role:assign', 'permission' => 1], ['contextid' => 1, 'roleid' => 11, 'capability' => 'enrol/manual:enrol', 'permission' => 1]]);

        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/setup-check')->assertOk()->json('data');
        $this->assertSame('OK', $this->checkStatus($data, 'assign_student'));
        $this->assertSame('OK', $this->checkStatus($data, 'assign_teacher'));

        // A site administrator passes outright.
        $m->table('role_assignments')->delete();
        $m->table('config')->where('name', 'siteadmins')->update(['value' => '2,'.self::WS_USER]);
        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/setup-check')->assertOk()->json('data');
        $this->assertSame('OK', $this->checkStatus($data, 'assign_student'));
    }

    public function test_duplicate_moodle_accounts_are_shown_and_the_person_is_relinked(): void
    {
        $admin = $this->admin('b');
        $person = User::query()->create(['email' => 'dup'.substr(md5(uniqid('', true)), 0, 6).'@test.local', 'username' => 'dup'.substr(md5(uniqid('', true)), 0, 6), 'first_name' => 'D', 'last_name' => 'P', 'password_hash' => bcrypt('x')]);
        $m = DB::connection('moodle');
        $m->table('user')->insert([
            ['id' => 141, 'username' => 'dp1', 'email' => $person->email, 'idnumber' => ''],
            ['id' => 200, 'username' => 'dp2', 'email' => $person->email, 'idnumber' => (string) $person->id],
        ]);
        MoodleSyncUser::query()->create(['user_id' => $person->id, 'moodle_user_id' => 141, 'moodle_username' => 'dp1', 'moodle_role' => 'student', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);

        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/accounts?search='.$person->email)->assertOk()->json('data');
        $this->assertSame(141, $data['linkedMoodleUserId']);
        $this->assertCount(2, $data['accounts']);
        $this->assertTrue(collect($data['accounts'])->firstWhere('moodleUserId', 200)['signsInHere']);
        $this->assertNotEmpty(collect($data['problems'])->filter(fn ($p) => str_contains($p, 'Single sign-on logs them into Moodle account #200')));

        // Linking to #200: it already holds their id number, so Moodle isn't changed.
        $this->mock(MoodleApiClient::class, fn ($mock) => $mock->shouldNotReceive('updateUsers'));
        $this->actingAs($admin, 'api')->postJson("/api/v1/moodle-sync/accounts/{$person->id}/link", ['moodleUserId' => 200])
            ->assertOk()->assertJsonPath('data.linkedMoodleUserId', 200);
        $this->assertSame(200, (int) MoodleSyncUser::query()->where('user_id', $person->id)->value('moodle_user_id'));

        // A student may not.
        $this->actingAs($person, 'api')->getJson('/api/v1/moodle-sync/accounts?search='.$person->email)->assertForbidden();
    }
}
