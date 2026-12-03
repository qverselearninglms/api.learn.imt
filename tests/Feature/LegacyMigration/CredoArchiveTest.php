<?php

namespace Tests\Feature\LegacyMigration;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-29: every archived old-portal Credo payment with who paid it (name,
 * email from the archived person record), and crediting one that wasn't
 * brought across to a portal account.
 */
class CredoArchiveTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'ca'.substr(md5(uniqid('', true)), 0, 6);
    }

    private function user(?string $role = null, string $suffix = ''): User
    {
        $user = User::query()->create(['email' => "{$this->u}{$suffix}@test.local", 'username' => "{$this->u}{$suffix}", 'first_name' => 'Ada', 'last_name' => 'Eze', 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user;
    }

    private function archived(string $status, int $personId): int
    {
        DB::table('legacy_archive_rows')->insertOrIgnore(['legacy_table' => 'application_payments', 'legacy_id' => (string) $personId,
            'data' => json_encode(['first_name' => 'Ngozi', 'last_name' => 'Okafor', 'email' => "ngozi{$this->u}@old.test", 'phone_number' => '0803']), 'row_hash' => str_repeat('a', 64)]);

        return DB::table('legacy_credo_payments')->insertGetId(['source_table' => 'payment_logs', 'legacy_id' => random_int(1_000_000, 9_000_000), 'legacy_user_id' => $personId,
            'payment_type' => 'tuition', 'fee_category' => 'TUITION', 'amount' => 97500, 'reference' => "REF{$this->u}{$status}", 'status' => $status === 'NOT_PAID' ? 'failed' : 'successful',
            'academic_session' => '2025/2026', 'import_status' => $status, 'legacy_created_at' => now()->subYear()]);
    }

    public function test_the_list_shows_who_paid_and_a_payment_is_credited_to_a_person(): void
    {
        $admin = $this->user('super_admin', 'sa');
        $student = $this->user(null, 'st');
        $fee = FeeType::query()->create(['name' => "Tuition {$this->u}", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL']);
        $person = random_int(900_000, 999_999);
        $id = $this->archived('NO_PERSON', $person);

        $rows = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/payments?importStatus=NO_PERSON&search='.urlencode("ngozi{$this->u}"))->assertOk()->json('data');
        $this->assertSame('Ngozi Okafor', $rows[0]['payer']['name']);
        $this->assertSame("ngozi{$this->u}@old.test", $rows[0]['payer']['email']);
        $this->assertTrue($rows[0]['canCredit']);

        $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/payments/person?email='.urlencode($student->email))->assertOk()->assertJsonPath('data.userId', $student->id);

        $this->actingAs($admin, 'api')->postJson("/api/v1/system/legacy-migration/payments/$id/credit", ['userId' => $student->id, 'feeTypeId' => $fee->id])->assertOk()
            ->assertJsonPath('data.invoiceStatus', 'PARTIALLY_PAID');
        $this->assertSame('IMPORTED', DB::table('legacy_credo_payments')->where('id', $id)->value('import_status'));
        $this->assertTrue(DB::table('payments')->where('reference_number', "REF{$this->u}NO_PERSON")->where('status', 'COMPLETED')->exists());

        $this->actingAs($admin, 'api')->postJson("/api/v1/system/legacy-migration/payments/$id/credit", ['userId' => $student->id, 'feeTypeId' => $fee->id])->assertStatus(409);
    }

    public function test_an_unsuccessful_payment_is_not_credited_and_only_a_super_admin_sees_the_list(): void
    {
        $admin = $this->user('super_admin', 'sa');
        $student = $this->user(null, 'st');
        $fee = FeeType::query()->create(['name' => "Tuition {$this->u}", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL']);
        $id = $this->archived('NOT_PAID', random_int(900_000, 999_999));

        $this->actingAs($admin, 'api')->postJson("/api/v1/system/legacy-migration/payments/$id/credit", ['userId' => $student->id, 'feeTypeId' => $fee->id])->assertStatus(409);
        $this->actingAs($this->user('admin', 'ad'), 'api')->getJson('/api/v1/system/legacy-migration/payments')->assertForbidden();
    }
}
