<?php

namespace Tests\Feature\LegacyMigration;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * 2026-11-29: "Query reference" asks Credo who paid an unmatched old payment,
 * finds the person, and works out the fee from the amount and the session
 * from the payment date. Repeated references can be removed.
 */
class CredoQueryReferenceTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'qr'.substr(md5(uniqid('', true)), 0, 6);
    }

    private function superAdmin(): User
    {
        $u = User::query()->create(['email' => "{$this->u}sa@test.local", 'username' => "{$this->u}sa", 'first_name' => 'S', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $u->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        return $u;
    }

    private function archived(string $status, string $ref): int
    {
        return DB::table('legacy_credo_payments')->insertGetId(['source_table' => 'payment_logs', 'legacy_id' => random_int(1_000_000, 9_000_000), 'legacy_user_id' => random_int(900_000, 999_999),
            'payment_type' => 'tuition', 'fee_category' => 'TUITION', 'amount' => 97500, 'reference' => $ref, 'status' => 'successful',
            'import_status' => $status, 'legacy_created_at' => now()->subMonths(3)]);
    }

    public function test_credo_names_the_payer_and_the_fee_and_session_follow_from_amount_and_date(): void
    {
        $mp = MajorProgram::query()->create(['code' => "M{$this->u}", 'name' => "Major {$this->u}"]);
        $session = AcademicSession::query()->create(['name' => substr("S{$this->u}", 0, 20), 'start_date' => now()->subMonths(6), 'end_date' => now()->addMonths(6), 'is_active' => true, 'major_program_id' => $mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac {$this->u}", 'code' => substr($this->u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept {$this->u}", 'code' => substr($this->u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco {$this->u}", 'code' => substr("E{$this->u}", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $payer = User::query()->create(['email' => "payer{$this->u}@mail.test", 'username' => "p{$this->u}", 'first_name' => 'Chi', 'last_name' => 'Obi', 'password_hash' => bcrypt('x')]);
        Student::query()->create(['user_id' => $payer->id, 'matric_number' => "M{$this->u}", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE']);
        $tuition = FeeType::query()->create(['name' => "Tuition {$this->u}", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $session->id]);
        $id = $this->archived('NO_PERSON', "CRD{$this->u}");

        $gateway = Mockery::mock(PaymentGatewayContract::class);
        $gateway->shouldReceive('verifyTransaction')->with("CRD{$this->u}")->andReturn(['status' => 'success', 'amount' => 97500.0, 'message' => 'Successfully processed',
            'gatewayResponse' => ['transRef' => 'T1', 'transAmount' => 97500, 'transactionDate' => now()->subMonths(3)->toIso8601String(), 'customer' => ['customerEmail' => strtoupper($payer->email)]]]);
        $this->mock(PaymentGatewayResolver::class, fn ($m) => $m->shouldReceive('resolve')->with('credo')->andReturn($gateway));

        $data = $this->actingAs($this->superAdmin(), 'api')->postJson("/api/v1/system/legacy-migration/payments/$id/query")->assertOk()->json('data');
        $this->assertTrue($data['credo']['found']);
        $this->assertSame($payer->id, $data['suggestion']['userId']);
        $this->assertSame('credo email', $data['candidates'][0]['matchedBy']);
        $this->assertSame($tuition->id, $data['suggestion']['feeTypeId']);
        $this->assertSame('HALF', $data['fees'][0]['kind']);
        $this->assertSame($session->id, $data['suggestion']['sessionId']);
    }

    public function test_when_credo_cannot_be_asked_the_old_portal_email_is_used(): void
    {
        $payer = User::query()->create(['email' => "old{$this->u}@mail.test", 'username' => "o{$this->u}", 'first_name' => 'Ada', 'last_name' => 'Uche', 'password_hash' => bcrypt('x')]);
        $id = $this->archived('NO_PERSON', "OLD{$this->u}");
        DB::table('legacy_credo_payments')->where('id', $id)->update(['legacy_email' => $payer->email]);
        $this->mock(PaymentGatewayResolver::class, fn ($m) => $m->shouldReceive('resolve')->andThrow(new \RuntimeException('Credo is not configured')));

        $data = $this->actingAs($this->superAdmin(), 'api')->postJson("/api/v1/system/legacy-migration/payments/$id/query")->assertOk()->json('data');
        $this->assertFalse($data['credo']['found']);
        $this->assertSame($payer->id, $data['suggestion']['userId']);
    }

    public function test_repeated_references_are_removed_from_the_list_and_totals(): void
    {
        $admin = $this->superAdmin();
        $dup = $this->archived('DUPLICATE', "DUP{$this->u}");

        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/payments/remove-duplicates')->assertOk();
        $this->assertSame('REMOVED_DUPLICATE', DB::table('legacy_credo_payments')->where('id', $dup)->value('import_status'));
        $ids = array_column($this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/payments?search=DUP'.$this->u)->assertOk()->json('data'), 'id');
        $this->assertNotContains($dup, $ids);
    }
}
