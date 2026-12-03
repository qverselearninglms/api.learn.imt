<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Modules\Audit\Services\StaffAlertService;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-19: old-portal adjustments with no Credo reference found. Bursary
 * enters the reference (checked at Credo at once) or confirms the row
 * against the bank statement. Staff alerts go out once per problem.
 */
class PaymentCheckReferenceTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;
    private int $invoiceId;
    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'pr' . substr(md5(uniqid('', true)), 0, 8);
        $this->superAdmin = $this->user("sa$u", 'super_admin');
        $payer = $this->user("p$u", 'applicant');
        $feeType = DB::table('fee_types')->insertGetId(['name' => "Application Fee $u", 'amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $this->invoiceId = DB::table('invoices')->insertGetId(['user_id' => $payer->id, 'fee_type_id' => $feeType, 'invoice_number' => "INV-APP-$u", 'amount' => 100, 'amount_paid' => 100, 'status' => 'PAID', 'due_date' => now(), 'issued_by' => $payer->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function payment(string $reference, array $extra = []): Payment
    {
        return Payment::query()->forceCreate($extra + [
            'invoice_id' => $this->invoiceId, 'amount' => 100, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY',
            'reference_number' => $reference, 'status' => 'COMPLETED', 'is_test_mode' => false,
            'gateway_check_status' => 'NOT_CHECKABLE', 'gateway_check_message' => 'No Credo reference', 'paid_at' => now(),
        ]);
    }

    private function credoAnswers(array $answer): void
    {
        $client = $this->createMock(PaymentGatewayContract::class);
        $client->method('verifyTransaction')->willReturn($answer);
        $resolver = $this->createMock(PaymentGatewayResolver::class);
        $resolver->method('resolve')->willReturn($client);
        $this->app->instance(PaymentGatewayResolver::class, $resolver);
    }

    public function test_an_entered_reference_is_checked_at_credo_and_confirms_the_row(): void
    {
        $p = $this->payment("LEGACY-ADJ-{$this->invoiceId}-a1");
        $this->credoAnswers(['status' => 'success', 'amount' => 100.0]);

        $this->actingAs($this->superAdmin, 'api')->getJson('/api/v1/fees/payment-checks?filter=needs_reference')
            ->assertOk()->assertJsonFragment(['id' => $p->id]);

        $this->actingAs($this->superAdmin, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/reference", ['reference' => "CRD{$this->u}X"])
            ->assertOk()
            ->assertJsonPath('data.check.status', 'CONFIRMED')
            ->assertJsonPath('data.gatewayReference', "CRD{$this->u}X");
    }

    public function test_a_reference_already_counted_elsewhere_is_refused(): void
    {
        $this->payment("PAY-{$this->u}", ['gateway' => 'credo', 'method' => 'GATEWAY', 'gateway_transaction_id' => "CRD{$this->u}Y"]);
        $p = $this->payment("LEGACY-ADJ-{$this->invoiceId}-a2");

        $this->actingAs($this->superAdmin, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/reference", ['reference' => "CRD{$this->u}Y"])
            ->assertStatus(422);
        $this->assertNull($p->fresh()->gateway_transaction_id);
    }

    public function test_bursary_confirms_a_row_against_the_bank_statement(): void
    {
        $p = $this->payment("LEGACY-ADJ-{$this->invoiceId}-a3");

        $this->actingAs($this->superAdmin, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/confirm", ['note' => 'Seen on the March bank statement'])
            ->assertOk()->assertJsonPath('data.check.status', 'CONFIRMED');
        $this->assertStringContainsString('March bank statement', $p->fresh()->gateway_check_message);
    }

    public function test_a_staff_alert_reaches_admins_once_per_problem(): void
    {
        $admin = $this->user("ad{$this->u}", 'admin');
        $alerts = app(StaffAlertService::class);
        $alerts->alert("test|{$this->u}", 'Server error: test', 'body');
        $alerts->alert("test|{$this->u}", 'Server error: test', 'body');

        $this->assertSame(1, DB::table('notifications')->where('user_id', $admin->id)->count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', $this->superAdmin->id)->count());
    }

    public function test_unmatched_old_portal_rows_go_back_to_not_checked(): void
    {
        $unmatched = $this->payment("LEGACY-ADJ-{$this->invoiceId}-a7");
        $confirmed = $this->payment("LEGACY-ADJ-{$this->invoiceId}-a8", ['gateway_check_status' => 'CONFIRMED']);

        $this->actingAs($this->superAdmin, 'api')->postJson('/api/v1/fees/payment-checks/recheck-unmatched')->assertOk();

        $this->assertNull($unmatched->fresh()->gateway_check_status);
        $this->assertSame('CONFIRMED', $confirmed->fresh()->gateway_check_status);
    }
}
