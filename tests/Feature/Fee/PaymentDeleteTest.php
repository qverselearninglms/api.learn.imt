<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026-11-26: a super admin deletes any payment from the payments list, with a reason. */
class PaymentDeleteTest extends TestCase
{
    use DatabaseTransactions;

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    public function test_a_payment_is_deleted_with_a_reason_and_its_invoice_recalculated(): void
    {
        $u = 'dl'.substr(md5(uniqid('', true)), 0, 8);
        $sa = $this->user("sa$u", 'super_admin');
        $payer = $this->user("p$u", 'student');
        $fee = FeeType::query()->create(['name' => "Fee $u", 'category' => 'OTHER', 'amount' => 5000, 'is_active' => true]);
        $invoice = Invoice::query()->create(['user_id' => $payer->id, 'invoice_number' => "I$u", 'fee_type_id' => $fee->id,
            'amount' => 5000, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $sa->id]);
        $p = Payment::query()->create(['invoice_id' => $invoice->id, 'amount' => 5000, 'method' => 'GATEWAY', 'gateway' => 'credo',
            'reference_number' => "DL-$u", 'status' => 'COMPLETED', 'paid_at' => '2040-03-01 10:00:00', 'is_test_mode' => false]);
        \App\Modules\Fee\Services\PaymentCheckService::recompute($invoice->id);
        $this->assertSame('PAID', $invoice->fresh()->status);

        // A reason is required; students can't.
        $this->actingAs($sa, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/delete", [])->assertStatus(422);
        $this->actingAs($payer, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/delete", ['reason' => 'Recorded twice'])->assertForbidden();

        $this->actingAs($sa, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/delete", ['reason' => 'Recorded twice'])->assertOk();
        $this->assertDatabaseMissing('payments', ['id' => $p->id]);
        $this->assertNotSame('PAID', $invoice->fresh()->status);
        $this->assertEquals(0, (float) $invoice->fresh()->amount_paid);
        $this->assertTrue(DB::table('audit_logs')->where('entity_type', 'Payment')->where('entity_id', $p->id)->where('action', 'DELETE')->exists());
    }
}
