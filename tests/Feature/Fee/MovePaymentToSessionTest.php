<?php

namespace Tests\Feature\Fee;

use App\Models\Academic\AcademicSession;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026-11-29: a payment moved onto the same kind of invoice for another session; both invoices recalculated. */
class MovePaymentToSessionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_tuition_payment_moves_to_the_other_sessions_invoice(): void
    {
        $u = 'mv'.substr(md5(uniqid('', true)), 0, 6);
        $y1 = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now()->addYears(40), 'end_date' => now()->addYears(41), 'is_active' => false]);
        $y2 = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => now()->addYears(41), 'end_date' => now()->addYears(42), 'is_active' => false]);
        $f1 = FeeType::query()->create(['name' => "T1 $u", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $y1->id]);
        $f2 = FeeType::query()->create(['name' => "T2 $u", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $y2->id]);
        $mk = fn (string $s) => User::query()->create(['email' => "$u$s@test.local", 'username' => "$u$s", 'first_name' => 'A', 'last_name' => 'B', 'password_hash' => bcrypt('x')]);
        [$student, $admin] = [$mk('s'), $mk('a')];
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $inv = DB::table('invoices')->insertGetId(['user_id' => $student->id, 'invoice_number' => "I-$u", 'fee_type_id' => $f2->id, 'session_id' => $y2->id, 'amount' => 195000,
            'amount_paid' => 97500, 'due_date' => now(), 'status' => 'PARTIALLY_PAID', 'issued_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $pay = DB::table('payments')->insertGetId(['invoice_id' => $inv, 'amount' => 97500, 'method' => 'GATEWAY', 'reference_number' => "R$u", 'status' => 'COMPLETED', 'paid_at' => now()]);

        $this->actingAs($admin, 'api')->postJson("/api/v1/fees/payment-checks/$pay/move", ['sessionId' => $y1->id])->assertOk();

        $target = DB::table('payments')->where('id', $pay)->value('invoice_id');
        $this->assertNotSame($inv, (int) $target);
        $this->assertSame($f1->id, (int) DB::table('invoices')->where('id', $target)->value('fee_type_id'), 'made from that session\'s fee');
        $this->assertEquals(97500, (float) DB::table('invoices')->where('id', $target)->value('amount_paid'));
        $this->assertEquals(0, (float) DB::table('invoices')->where('id', $inv)->value('amount_paid'));
        $this->actingAs($admin, 'api')->postJson("/api/v1/fees/payment-checks/$pay/move", ['sessionId' => $y1->id])->assertStatus(422);
    }
}
