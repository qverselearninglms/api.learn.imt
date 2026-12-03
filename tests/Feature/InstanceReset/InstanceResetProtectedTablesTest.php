<?php

namespace Tests\Feature\InstanceReset;

use App\Modules\InstanceReset\Jobs\InstanceResetJob;
use App\Modules\InstanceReset\ResetCatalogue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Instance reset never touches the configuration (2026-11-19): a reset
 * wiped ESUT's admission form questions. Runs the real reset job end to end.
 *
 * TRUNCATE commits on its own and cannot be rolled back, so this cannot use
 * DatabaseTransactions on the shared test database like the other tests.
 * It creates a scratch database, migrates it, runs the reset there and
 * drops it afterwards, even when the test fails.
 */
class InstanceResetProtectedTablesTest extends TestCase
{
    private ?string $scratch = null;
    private string $originalDatabase = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL (TRUNCATE path).');
        }
        if ((new ExecutableFinder())->find('mysqldump') === null) {
            $this->markTestSkipped('Needs mysqldump: the reset takes a backup before deleting anything.');
        }

        $this->originalDatabase = (string) config('database.connections.mysql.database');
        $name = $this->originalDatabase . '_reset_' . substr(md5(uniqid('', true)), 0, 8);
        try {
            DB::statement("CREATE DATABASE `{$name}`");
        } catch (\Throwable $e) {
            $this->markTestSkipped('Cannot create a scratch database: ' . $e->getMessage());
        }
        $this->scratch = $name;

        config(['database.connections.mysql.database' => $name]);
        DB::purge('mysql');
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--class' => 'RoleSeeder', '--force' => true]);
    }

    protected function tearDown(): void
    {
        if ($this->scratch !== null) {
            config(['database.connections.mysql.database' => $this->originalDatabase]);
            DB::purge('mysql');
            DB::statement("DROP DATABASE IF EXISTS `{$this->scratch}`");
        }

        parent::tearDown();
    }

    private function user(string $u, string $role): int
    {
        $id = (int) DB::table('users')->insertGetId(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'T', 'last_name' => $u, 'password_hash' => bcrypt('x'), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_roles')->insert(['user_id' => $id, 'role_id' => DB::table('roles')->where('name', $role)->value('id')]);

        return $id;
    }

    /** @return array<string, array{count: int, maxId: int|null}> */
    private function protectedState(): array
    {
        $out = [];
        foreach (array_keys(ResetCatalogue::RESET_PROTECTED_TABLES) as $t) {
            // The reset's own run-state legitimately gains rows (its run steps).
            if (str_starts_with($t, 'instance_reset_') || ! DB::getSchemaBuilder()->hasTable($t)) {
                continue;
            }
            $hasId = DB::getSchemaBuilder()->hasColumn($t, 'id');
            $out[$t] = ['count' => DB::table($t)->count(), 'maxId' => $hasId ? DB::table($t)->max('id') : null];
        }

        return $out;
    }

    public function test_an_admissions_reset_empties_instance_data_and_leaves_protected_tables_unchanged(): void
    {
        $superAdmin = $this->user('sa', 'super_admin');
        $staff = $this->user('staff', 'admin');
        $applicant = $this->user('applicant', 'applicant');

        // Protected configuration: the seeded admission steps and questions, plus our own.
        $mp = (int) DB::table('major_programs')->insertGetId(['code' => 'MPX', 'name' => 'Major X']);
        $step = (int) DB::table('admission_step_definitions')->insertGetId(['group' => 'FORM', 'step_key' => 'PERSONAL_INFO', 'step_order' => 1, 'label' => 'About you', 'is_required' => true, 'is_active' => true, 'major_program_id' => $mp, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admission_form_fields')->insert(['admission_step_definition_id' => $step, 'key' => 'town', 'label' => 'Town', 'type' => 'TEXT', 'order' => 1, 'is_required' => true, 'is_active' => true, 'locked_required' => false, 'width' => 'FULL', 'repeatable' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertGreaterThan(1, DB::table('admission_form_fields')->count(), 'migrations seed the standard questions');

        // Instance data in RESET tables.
        $problem = ['action' => 'x', 'method' => 'GET', 'path' => 'api/v1/x', 'status' => 500, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('user_problem_events')->insert([$problem, $problem]);
        DB::table('audit_logs')->insert(['user_id' => $staff, 'action' => 'TEST', 'entity_type' => 'Test', 'entity_id' => 1]);

        $before = $this->protectedState();

        $runId = (int) DB::table('instance_reset_runs')->insertGetId([
            'preview_id' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'queued',
            'requested_groups' => json_encode(['admissions']), 'resolved_groups' => json_encode(['admissions', 'finance-transactions', 'communications']),
            'started_by_user_id' => $superAdmin, 'started_by_name' => 'sa', 'confirmation_text' => 'RESET',
            'survivor_user_ids' => json_encode([$superAdmin]), 'started_at' => now(),
        ]);
        app()->call([new InstanceResetJob($runId), 'handle']);

        $run = DB::table('instance_reset_runs')->find($runId);
        $this->assertSame('completed', $run->status, "run ended {$run->status}: {$run->error_code} {$run->error}");

        // Protected tables: same row count and MAX(id) as before.
        $this->assertSame($before, $this->protectedState());
        $this->assertSame('Town', DB::table('admission_form_fields')->where('admission_step_definition_id', $step)->value('label'));

        // RESET tables: empty (audit_logs holds only the reset's own entry, written after the delete phase).
        $this->assertSame(0, DB::table('user_problem_events')->count());
        $this->assertSame(['INSTANCE_RESET'], DB::table('audit_logs')->pluck('action')->all());

        // Accounts: the applicant goes; staff and the super admin stay, with their role grants.
        $this->assertNull(DB::table('users')->find($applicant));
        $this->assertNotNull(DB::table('users')->find($staff));
        $this->assertTrue(DB::table('user_roles')->where('user_id', $superAdmin)->exists(), 'super admin keeps the role grant');
        $this->assertTrue(DB::table('user_roles')->where('user_id', $staff)->exists());
    }

    public function test_a_catalogue_listing_a_protected_table_is_refused(): void
    {
        ResetCatalogue::assertConsistent(); // the real catalogue is fine

        $job = (new \ReflectionClass(InstanceResetJob::class))->newInstanceWithoutConstructor();
        $this->expectException(\LogicException::class);
        (new \ReflectionMethod($job, 'deleteTable'))->invoke($job, 'admission_form_fields');
    }
}
