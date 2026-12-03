<?php

namespace Tests\Feature\Fee;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-26: a payment's session never blocks deleting a session; the
 * payment is placed again by its date. A date no session covers (paid before
 * the first session began) goes to the next session to start.
 */
class PaymentSessionDeleteTest extends TestCase
{
    use DatabaseTransactions;

    public function test_deleting_a_session_moves_its_payments_to_the_next_session(): void
    {
        $u = 'pd'.substr(md5(uniqid('', true)), 0, 8);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $wrong = AcademicSession::query()->create(['name' => substr("W$u", 0, 20), 'start_date' => '2038-01-01', 'end_date' => '2038-07-31', 'is_active' => false, 'major_program_id' => $mp->id]);
        $first = AcademicSession::query()->create(['name' => substr("F$u", 0, 20), 'start_date' => '2038-10-01', 'end_date' => '2039-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);

        $sa = User::query()->create(['email' => "sa$u@test.local", 'username' => "sa$u", 'first_name' => 'S', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $sa->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $payer = User::query()->create(['email' => "p$u@test.local", 'username' => "p$u", 'first_name' => 'P', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        $fee = FeeType::query()->create(['name' => "Hostel $u", 'category' => 'HOSTEL', 'amount' => 10000, 'is_active' => true, 'major_program_id' => $mp->id]);
        $invoice = Invoice::query()->create(['user_id' => $payer->id, 'invoice_number' => "I$u", 'fee_type_id' => $fee->id,
            'amount' => 10000, 'amount_paid' => 0, 'due_date' => '2038-06-01', 'status' => 'PENDING', 'issued_by' => $sa->id]);
        $payment = Payment::query()->create(['invoice_id' => $invoice->id, 'amount' => 10000, 'method' => 'GATEWAY', 'gateway' => 'credo',
            'reference_number' => "PD-$u", 'status' => 'COMPLETED', 'paid_at' => '2038-06-08 12:00:00', 'is_test_mode' => false]);
        $this->assertSame($wrong->id, (int) $payment->session_id);

        $preview = $this->actingAs($sa, 'api')->getJson("/api/v1/academic-sessions/{$wrong->id}/delete-preview")->assertOk()->json('data');
        $this->assertNotContains('payments', array_column($preview['direct_dependencies'], 'table'), 'payments do not block');

        $this->actingAs($sa, 'api')->postJson("/api/v1/academic-sessions/{$wrong->id}/delete", ['mode' => 'delete_semesters', 'target_session_id' => null])->assertOk();

        $this->assertDatabaseMissing('academic_sessions', ['id' => $wrong->id]);
        $payment->refresh();
        $this->assertSame($first->id, (int) $payment->session_id, 'paid before the first session began: that session');
        $this->assertSame('PAYMENT_DATE', $payment->session_source);
    }
}
