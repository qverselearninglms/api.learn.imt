<?php

namespace Tests\Feature\LegacyMigration;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\PaymentGateway;
use App\Models\User;
use App\Modules\Fee\Services\GatewayAssignmentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Legacy migration end to end, against the REAL old schema
 * (tests/Fixtures/legacy_odl_schema.sql = odl.esut.api's
 * database/schema/mysql-schema.sql) loaded into a separate database
 * (LEGACY_TEST_DB_DATABASE, default "legacy_ci", created if missing).
 * Steps run inline (config legacy_migration.runner = inline).
 */
class LegacyMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'old-portal-secret';

    private string $hash;

    protected function setUp(): void
    {
        parent::setUp();

        $legacyDb = env('LEGACY_TEST_DB_DATABASE', 'legacy_ci');
        $mysql = config('database.connections.mysql');
        config([
            'database.connections.legacy_bootstrap' => array_merge($mysql, ['database' => null]),
            'database.connections.legacy' => array_merge($mysql, ['database' => $legacyDb, 'prefix' => '']),
            'legacy_migration.runner' => 'inline',
            'legacy_migration.current_session' => '2025/2026',
            'moodle.auto_sync_enabled' => false,
        ]);
        DB::purge('legacy');
        DB::connection('legacy_bootstrap')->statement("CREATE DATABASE IF NOT EXISTS `$legacyDb`");
        $legacy = DB::connection('legacy');
        $schema = file_get_contents(base_path('tests/Fixtures/legacy_odl_schema.sql'));
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $schema) as $statement) {
            if (trim($statement) !== '') {
                $legacy->unprepared($statement);
            }
        }

        // TransactPay is the ready default gateway.
        $this->mock(GatewayAssignmentService::class, function (MockInterface $m) {
            $m->shouldReceive('effectiveGateway')->andReturn(new PaymentGateway(['provider' => 'transactpay', 'display_name' => 'TransactPay']));
        });

        // The fee types the bursary bills with now.
        DB::table('fee_types')->whereIn('category', ['APPLICATION', 'ACCEPTANCE', 'TUITION'])->update(['is_active' => false]);
        foreach ([['Application Fee', 'APPLICATION', 10000], ['Acceptance Fee', 'ACCEPTANCE', 30000], ['Tuition Fee', 'TUITION', 195000]] as [$name, $category, $amount]) {
            DB::table('fee_types')->insert([
                'name' => $name, 'amount' => $amount, 'category' => $category, 'is_recurring' => false, 'is_active' => true,
                'student_type' => 'ALL', 'is_mandatory' => true, 'allow_installments' => $category === 'TUITION',
            ]);
        }

        $this->hash = Hash::make(self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $legacy = DB::connection('legacy');
        $legacy->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($legacy->select('SHOW TABLES') as $row) {
            $legacy->statement('DROP TABLE IF EXISTS `' . array_values((array) $row)[0] . '`');
        }
        DB::disconnect('legacy');
        DB::disconnect('legacy_bootstrap');
        parent::tearDown();
    }

    // ------------------------------------------------------------------ data

    private function seedLegacy(): void
    {
        $l = DB::connection('legacy');
        $now = '2025-10-01 10:00:00';
        $l->table('faculties')->insert(['id' => 1, 'faculty_name' => 'Faculty of Management Sciences', 'faculty_code' => 'FMS', 'status' => 1]);
        $l->table('departments')->insert(['id' => 7, 'faculty_id' => 1, 'department_name' => 'Business Administration', 'department_code' => 'BUA', 'status' => 1]);

        // An admitted student (online applicant) with Credo receipts.
        $l->table('application_payments')->insert([
            'id' => 101, 'first_name' => 'Ada', 'last_name' => 'Obi', 'other_name' => 'N', 'program' => 'DEGREE', 'level' => '200',
            'academic_session' => '2024-2025', 'current_academic_session' => '2025-2026', 'department_id' => 7, 'faculty_id' => 1,
            'nationality' => 'Nigerian', 'state' => 'Enugu', 'phone_number' => '08030000001', 'email' => 'Ada.Obi@Example.com',
            'gender' => 'female', 'password' => $this->hash, 'reference' => 'APP-REF-101', 'amount' => 10000, 'reg_number' => 'ESUT/ODL/2024/001',
            'admission_status' => 'ADMITTED', 'application_payment_status' => 'FULLY_PAID', 'acceptance_fee_payment_status' => 'FULLY_PAID',
            'tuition_payment_status' => 'PART_PAID', 'tuition_amount_paid' => 100000, 'progress_status' => 'ACCEPTED', 'created_at' => '2024-10-05 09:00:00',
        ]);
        $l->table('application_forms')->insert([
            'user_id' => 101, 'gender' => 'Female', 'lga' => 'Nsukka', 'hometown_address' => '1 Home Rd', 'contact_address' => '2 Contact St',
            'disability' => 'None', 'passport' => 'https://img/ada.jpg', 'next_of_kin_name' => 'Mama Obi', 'next_of_kin_phone_number' => '08030000009',
        ]);
        $l->table('payment_logs')->insert([
            ['id' => 1, 'user_id' => 101, 'payment_type' => 'Application Fee', 'amount' => 10000, 'reference' => 'CREDO-APP-1', 'status' => 'Paid', 'academic_session' => null, 'created_at' => '2024-09-20 10:00:00'],
            ['id' => 2, 'user_id' => 101, 'payment_type' => 'Tuition Fee Payment', 'amount' => 100000, 'reference' => 'CREDO-TUI-2', 'status' => 'Paid', 'academic_session' => '2025-2026', 'created_at' => $now],
            ['id' => 3, 'user_id' => 101, 'payment_type' => 'Tuition Fee Payment', 'amount' => 100000, 'reference' => 'CREDO-TUI-3', 'status' => 'failed', 'academic_session' => '2025-2026', 'created_at' => $now],
        ]);
        // The same student again in the users table (Excel import): one account.
        $l->table('users')->insert([
            'id' => 101, 'first_name' => 'Ada', 'last_name' => 'Obi', 'role' => 'STUDENT', 'program' => 'DEGREE', 'level' => '200',
            'department_id' => 7, 'nationality' => 'Nigerian', 'phone_number' => '08030000001', 'email' => 'ada.obi@example.com',
            'password' => $this->hash, 'amount' => 0, 'reg_number' => 'ESUT/ODL/2024/001',
        ]);
        // A tutor.
        $l->table('users')->insert([
            'id' => 5, 'first_name' => 'Tunde', 'last_name' => 'Tutor', 'role' => 'TEACHER', 'department_id' => 7, 'nationality' => 'Nigerian',
            'phone_number' => '08030000005', 'email' => 'tutor@example.com', 'password' => $this->hash, 'amount' => 0,
        ]);
        // An applicant who paid the application fee and filled the form.
        $l->table('application_payments')->insert([
            'id' => 202, 'first_name' => 'Bola', 'last_name' => 'Ade', 'program' => 'DEGREE', 'department_id' => 7, 'nationality' => 'Nigerian',
            'phone_number' => '08030000002', 'email' => 'bola@example.com', 'password' => $this->hash, 'reference' => 'APP-REF-202', 'amount' => 10000,
            'admission_status' => 'PENDING', 'application_payment_status' => 'FULLY_PAID', 'current_academic_session' => '2025-2026',
        ]);
        $l->table('application_forms')->insert([
            'user_id' => 202, 'gender' => 'Male', 'lga' => 'Udi', 'hometown_address' => 'x', 'contact_address' => 'y', 'disability' => 'No', 'passport' => 'p.jpg',
            'university' => 'University of Nigeria', 'degree' => 'BSc',
        ]);
        $l->table('payment_logs')->insert(['id' => 4, 'user_id' => 202, 'payment_type' => 'Application Fee', 'amount' => 10000, 'reference' => 'CREDO-APP-4', 'status' => 'Paid', 'created_at' => $now]);

        // A users-table student who paid tuition through the second Credo
        // flow (enrollments; one row per email), an unverified attempt by the
        // applicant, and a reference also in payment_logs (counted once).
        $l->table('users')->insert([
            'id' => 102, 'first_name' => 'Chidi', 'last_name' => 'Eze', 'role' => 'STUDENT', 'program' => 'DEGREE', 'level' => '100',
            'academic_session' => '2025-2026', 'department_id' => 7, 'nationality' => 'Nigerian', 'phone_number' => '08030000003',
            'email' => 'chidi@example.com', 'password' => $this->hash, 'amount' => 0, 'reg_number' => 'ESUT/ODL/2025/002',
        ]);
        $l->table('enrollments')->insert([
            ['id' => 1, 'first_name' => 'Chidi', 'last_name' => 'Eze', 'email' => 'chidi@example.com', 'reg_number' => 'ESUT/ODL/2025/002', 'academic_session' => '2025-2026', 'phone' => '0803', 'department' => 'BUA', 'programme' => 'DEGREE', 'paying_for' => 'Tuition Fee Payment', 'amount' => 195000, 'reference' => 'CREDO-ENR-1', 'payment_status' => 1, 'created_at' => $now],
            ['id' => 2, 'first_name' => 'Bola', 'last_name' => 'Ade', 'email' => 'bola@example.com', 'reg_number' => '', 'academic_session' => '2025-2026', 'phone' => '0803', 'department' => 'BUA', 'programme' => 'DEGREE', 'paying_for' => 'Tuition Fee Payment', 'amount' => 195000, 'reference' => 'CREDO-ENR-2', 'payment_status' => 0, 'created_at' => $now],
            ['id' => 3, 'first_name' => 'Ada', 'last_name' => 'Obi', 'email' => 'ada.obi@example.com', 'reg_number' => 'ESUT/ODL/2024/001', 'academic_session' => '2025-2026', 'phone' => '0803', 'department' => 'BUA', 'programme' => 'DEGREE', 'paying_for' => 'Tuition Fee Payment', 'amount' => 100000, 'reference' => 'CREDO-TUI-2', 'payment_status' => 1, 'created_at' => $now],
        ]);
        // An old-portal admin (separate `admins` table / guard).
        $l->table('admins')->insert(['id' => 1, 'first_name' => 'Old', 'last_name' => 'Admin', 'email' => 'boss@example.com', 'password' => $this->hash, 'created_at' => $now]);

        // Curriculum, registration, tutor assignment, result.
        $l->table('courses')->insert(['id' => 11, 'course_title' => 'Principles of Management', 'course_code' => 'BUA 201']);
        $l->table('course_categories')->insert(['id' => 3, 'faculty_id' => 1, 'department_id' => 7, 'level' => '200', 'semester' => '1', 'short_code' => 'BUA200-1']);
        $l->table('course_assignments')->insert(['course_id' => 11, 'course_category_id' => 3, 'credit_load' => 3]);
        $l->table('student_course_enrolments')->insert(['user_id' => 101, 'course_id' => 11, 'credit_load' => 3, 'created_at' => $now]);
        $l->table('tutor_course_assignment')->insert(['tutor_id' => 5, 'course_id' => 11, 'academic_session' => '2025-2026', 'academic_semester' => '1']);
        $l->table('student_results')->insert([
            'user_id' => 101, 'course_id' => 11, 'course_code' => 'BUA 201', 'credit_load' => 3, 'session' => '2024/2025', 'semester' => 'First',
            'in_course' => 25, 'exam' => '48', 'score' => 73, 'grade' => 'A', 'status' => 'published',
        ]);
    }

    private function superAdmin(): User
    {
        $u = 'lm' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Super', 'last_name' => 'Admin', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        return $user->fresh();
    }

    private function runMigrationStep(User $admin, string $step, bool $dryRun = false): array
    {
        $response = $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/runs', [
            'step' => $step, 'dryRun' => $dryRun, 'confirmation' => $dryRun ? null : $step,
        ]);
        $response->assertStatus(202);

        return $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/runs/' . $response->json('data.id'))->assertOk()->json('data');
    }

    private function newUserFor(string $legacyTable, int $legacyId): ?int
    {
        $id = DB::table('legacy_id_map')->where('legacy_table', $legacyTable)->where('legacy_id', (string) $legacyId)->where('entity', 'user')->value('new_id');

        return $id !== null ? (int) $id : null;
    }

    // ----------------------------------------------------------------- tests

    public function test_every_old_column_has_a_destination_that_exists_here(): void
    {
        $admin = $this->superAdmin();
        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/schema-compare')->assertOk()->json('data');

        $blocking = collect($data['problems'])->whereIn('code', ['UNMAPPED_TABLE', 'UNMAPPED_COLUMN', 'MISSING_TARGET'])->values();
        $this->assertSame([], $blocking->map(fn ($p) => "{$p['code']} {$p['table']}.{$p['column']}: {$p['message']}")->all());
        $invalid = collect($data['tables'])->flatMap(fn ($t) => collect($t['columns'])->flatMap(fn ($c) => collect($c['destinations'])->where('kind', 'invalid')->map(fn ($d) => "{$t['table']}.{$c['column']}: {$d['raw']}")));
        $this->assertSame([], $invalid->all());
        $this->assertSame(23, $data['summary']['tables'], '28 old tables minus 5 framework tables');
        $this->assertSame(0, $data['summary']['unmapped']);
    }

    public function test_values_too_long_for_the_new_columns_are_reported(): void
    {
        $this->seedLegacy();
        DB::connection('legacy')->table('application_payments')->where('id', 202)->update(['first_name' => str_repeat('B', 150)]);
        $admin = $this->superAdmin();

        $problems = collect($this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/schema-compare')->assertOk()->json('data.problems'));
        $tooLong = $problems->where('code', 'DATA_TOO_LONG')->firstWhere('column', 'first_name');
        $this->assertNotNull($tooLong, $problems->toJson());
        $this->assertSame('application_payments', $tooLong['table']);
        $this->assertSame(1, $tooLong['context']['rows']);
    }

    public function test_only_a_super_admin_can_use_it(): void
    {
        $u = 'lm' . substr(md5(uniqid('', true)), 0, 8);
        $admin = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/overview')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/runs', ['step' => 'preflight', 'dryRun' => false])->assertForbidden();
    }

    public function test_live_steps_wait_for_preflight_and_earlier_steps(): void
    {
        $this->seedLegacy();
        $admin = $this->superAdmin();

        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/runs', ['step' => 'structure', 'dryRun' => false, 'confirmation' => 'structure'])
            ->assertStatus(422)->assertJsonPath('code', 'STEP_BLOCKED');
        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/runs', ['step' => 'students', 'dryRun' => true])
            ->assertStatus(422)->assertJsonPath('code', 'STEP_BLOCKED');

        $this->assertSame('succeeded', $this->runMigrationStep($admin, 'preflight')['status']);
        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/runs', ['step' => 'archive', 'dryRun' => false, 'confirmation' => 'nope'])
            ->assertStatus(422)->assertJsonPath('code', 'CONFIRMATION_REQUIRED');
    }

    public function test_preflight_errors_do_not_block_live_runs(): void
    {
        $this->seedLegacy();
        // Two different people have the same email after normalization.
        DB::connection('legacy')->table('application_payments')->insert([
            'id' => 303, 'first_name' => 'Twin', 'last_name' => 'X', 'nationality' => 'N', 'phone_number' => '1', 'email' => ' bola@example.com', 'department_id' => 7,
            'password' => $this->hash, 'amount' => 0,
        ]);
        $admin = $this->superAdmin();

        $preflight = $this->runMigrationStep($admin, 'preflight');
        $this->assertGreaterThan(0, $preflight['issueCounts']['error']);

        $dry = $this->runMigrationStep($admin, 'archive', true);
        $this->assertSame('succeeded', $dry['status']);
        $this->assertTrue($dry['dryRun']);
        $this->assertGreaterThan(10, $dry['counts']['archive_row']['created'] ?? 0, json_encode($dry['counts']));
        $this->assertSame(0, DB::table('legacy_archive_rows')->count(), 'A dry run writes nothing.');

        // Open preflight errors are reported, not blocking.
        $archive = $this->runMigrationStep($admin, 'archive');
        $this->assertSame('succeeded', $archive['status'], implode("\n", $archive['output']));
        $this->assertStringContainsString('open preflight error(s): DUPLICATE_EMAIL', implode("\n", $archive['output']));

        $issue = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/issues?step=preflight&severity=error')->assertOk()->json('data.0');
        $this->assertSame('DUPLICATE_EMAIL', $issue['code']);
    }

    public function test_full_migration_keeps_logins_credits_credo_payments_and_history(): void
    {
        $this->seedLegacy();
        $admin = $this->superAdmin();

        foreach (['preflight', 'archive', 'structure', 'courses', 'staff', 'students', 'applicants', 'payments', 'enrollments', 'results'] as $step) {
            $run = $this->runMigrationStep($admin, $step);
            $this->assertSame('succeeded', $run['status'], "$step: " . ($run['error'] ?? '') . "\n" . implode("\n", $run['output']));
            $this->assertSame(0, $run['issueCounts']['error'], "$step had errors:\n" . implode("\n", $run['output']) . json_encode(DB::table('legacy_migration_issues')->where('severity', 'error')->pluck('message')));
        }

        // One account for the student on both old tables; same password; username = reg number.
        $userId = $this->newUserFor('application_payments', 101);
        $this->assertNotNull($userId);
        $this->assertSame($userId, $this->newUserFor('users', 101));
        $user = DB::table('users')->find($userId);
        $this->assertSame('ada.obi@example.com', $user->email);
        $this->assertSame('esut/odl/2024/001', $user->username);
        $this->assertSame($this->hash, $user->password_hash);
        $this->assertSame(0, (int) $user->must_reset_password);
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => 'ESUT/ODL/2024/001', 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => 'ada.obi@example.com', 'password' => self::PASSWORD])->assertOk();

        $student = DB::table('students')->where('user_id', $userId)->first();
        $this->assertSame('ESUT/ODL/2024/001', $student->matric_number);
        $this->assertSame(200, (int) DB::table('levels')->where('id', $student->current_level_id)->value('numeric_value'));
        $this->assertSame('Nsukka', $student->lga_of_origin);

        // Fees: nothing paid is charged again; part-paid tuition shows the real balance.
        $invoices = DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
            ->where('invoices.user_id', $userId)->get(['fee_types.category', 'invoices.*'])->keyBy('category');
        $this->assertSame('PAID', $invoices['APPLICATION']->status);
        $this->assertSame('PAID', $invoices['ACCEPTANCE']->status);
        $this->assertSame('PARTIALLY_PAID', $invoices['TUITION']->status);
        $this->assertEquals(195000, (float) $invoices['TUITION']->amount);
        $this->assertEquals(100000, (float) $invoices['TUITION']->amount_paid);

        $credo = DB::table('payments')->where('reference_number', 'CREDO-TUI-2')->first();
        $this->assertSame('credo', $credo->gateway); // the resolver's provider name (2026-11-18)
        $this->assertSame('COMPLETED', $credo->status);
        $this->assertSame('LEGACY_IMPORT', $credo->verified_via);
        $this->assertSame(0, DB::table('payments')->where('reference_number', 'CREDO-TUI-3')->count(), 'A failed Credo attempt is not a payment.');
        // Acceptance marked FULLY_PAID with no receipt -> LEGACY adjustment, flagged for the bursary.
        $this->assertEquals(30000, (float) DB::table('payments')->where('invoice_id', $invoices['ACCEPTANCE']->id)->where('gateway', 'LEGACY')->sum('amount'));
        $this->assertTrue(DB::table('legacy_migration_issues')->where('code', 'STATUS_WITHOUT_RECEIPT')->exists());

        // Every Credo row is archived, failed ones included.
        $this->assertSame(7, DB::table('legacy_credo_payments')->count(), 'payment_logs (4) + enrollments (3)');
        $this->assertSame('DUPLICATE', DB::table('legacy_credo_payments')->where('source_table', 'enrollments')->where('legacy_id', 3)->value('import_status'));
        $this->assertSame('NOT_PAID', DB::table('legacy_credo_payments')->where('source_table', 'enrollments')->where('legacy_id', 2)->value('import_status'));
        $this->assertSame(1, DB::table('payments')->where('gateway_transaction_id', 'CREDO-TUI-2')->count(), 'A reference in both Credo flows is credited once.');

        // Second Credo flow: users-table student paid tuition in full -> not charged again.
        $chidi = $this->newUserFor('users', 102);
        $chidiTuition = DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
            ->where('invoices.user_id', $chidi)->where('fee_types.category', 'TUITION')->first(['invoices.*']);
        $this->assertNotNull($chidiTuition);
        $this->assertSame('PAID', $chidiTuition->status);
        $this->assertSame('IMPORTED', DB::table('legacy_credo_payments')->where('source_table', 'enrollments')->where('legacy_id', 1)->value('import_status'));

        // Old-portal admins keep their login, as admin (never super admin).
        $boss = $this->newUserFor('admins', 1);
        $this->assertNotNull($boss);
        $this->assertSame(['admin'], DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $boss)->pluck('roles.name')->all());
        $this->postJson('/api/v1/auth/login', ['emailOrUsername' => 'boss@example.com', 'password' => self::PASSWORD])->assertOk();

        // Full copy: every business row kept, secrets not.
        $this->assertSame(2, DB::table('legacy_archive_rows')->where('legacy_table', 'application_payments')->count());
        $this->assertSame(3, DB::table('legacy_archive_rows')->where('legacy_table', 'enrollments')->count());
        $archivedAda = json_decode(DB::table('legacy_archive_rows')->where('legacy_table', 'application_payments')->where('legacy_id', '101')->value('data'), true);
        $this->assertSame('PART_PAID', $archivedAda['tuition_payment_status']);
        $this->assertSame('[not archived: secret]', $archivedAda['password']);
        $this->assertSame(0, DB::table('legacy_archive_rows')->where('legacy_table', 'migrations')->count());
        $this->assertSame('NOT_PAID', DB::table('legacy_credo_payments')->where('legacy_id', 3)->value('import_status'));
        $this->assertSame('IMPORTED', DB::table('legacy_credo_payments')->where('legacy_id', 2)->value('import_status'));

        // Applicant continues: applicant role, form, paid application fee.
        $applicantId = $this->newUserFor('application_payments', 202);
        $this->assertTrue(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $applicantId)->where('roles.name', 'applicant')->exists());
        $this->assertSame('pending', DB::table('admission_applications')->where('user_id', $applicantId)->value('status'));
        $this->assertTrue(DB::table('admission_program_choices')->where('user_id', $applicantId)->exists());
        $this->assertSame('PAID', DB::table('invoices')->where('user_id', $applicantId)->value('status'));
        $academicRecord = DB::table('application_academic_records')
            ->join('admission_applications', 'admission_applications.id', '=', 'application_academic_records.application_id')
            ->where('admission_applications.user_id', $applicantId)
            ->first();
        $this->assertNotNull($academicRecord);
        $this->assertSame('University of Nigeria', $academicRecord->institution);
        $this->assertSame('BSc', $academicRecord->qualification);

        // Tutor, registration, assignment, result.
        $tutorUser = $this->newUserFor('users', 5);
        $lecturer = DB::table('lecturers')->where('user_id', $tutorUser)->first();
        $this->assertNotNull($lecturer);
        $this->assertSame(1, DB::table('student_enrollments')->where('student_id', $student->id)->count());
        $this->assertSame(1, DB::table('course_offering_lecturers')->where('lecturer_id', $lecturer->id)->count());
        $grade = DB::table('grades')->where('student_id', $student->id)->first();
        $this->assertEquals(73, (float) $grade->total_score);
        $this->assertSame('PUBLISHED', $grade->status);
        $this->assertSame('MANUAL', $grade->source);

        // Re-running a step changes nothing.
        $again = $this->runMigrationStep($admin, 'students');
        $this->assertSame(0, $again['counts']['student']['created'] ?? 0);

        // Verify finds no unpaid-but-paid fee and no password loss.
        $verify = $this->runMigrationStep($admin, 'verify');
        $this->assertSame('succeeded', $verify['status'], ($verify['error'] ?? '') . "\n" . implode("\n", $verify['output']));
        $codes = DB::table('legacy_migration_issues')->where('run_id', $verify['id'])->where('severity', 'error')->pluck('code')->all();
        $this->assertNotContains('PAID_FEE_NOT_CREDITED', $codes);
        $this->assertNotContains('PASSWORD_DIFFERS', $codes);
        $this->assertNotContains('NOT_MIGRATED', $codes);
        $this->assertNotContains('CREDO_TOTAL_MISMATCH', $codes);

        // The screen's read endpoints.
        $overview = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/overview')->assertOk()->json('data');
        $this->assertTrue($overview['legacyConnection']['ok']);
        $this->assertCount(12, $overview['steps']);
        $this->assertSame(7, $overview['safety']['credoArchived']);
        $lookup = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/lookup?q=' . urlencode('ESUT/ODL/2024/001'))->assertOk()->json('data');
        $this->assertSame('application_payments', $lookup['legacy']['source']);
        $this->assertSame($userId, $lookup['migrated']['userId']);
        $this->assertTrue(collect($lookup['checks'])->every(fn ($c) => $c['ok'] || $c['label'] === 'Linked to Moodle'));
        $summary = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/payments/summary')->assertOk()->json('data');
        $this->assertEquals(10000 + 100000 + 10000 + 195000, $summary['importedAsPaid']['amount']);
        $this->assertNotEmpty($lookup['legacy']['archivedRecords']);
        $this->assertContains('enrollments', array_column($lookup['legacy']['payments'], 'source'));
        $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/lookup?q=nobody-at-all')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }
}
