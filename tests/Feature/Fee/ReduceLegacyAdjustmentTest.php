<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026-12-01: an old-portal adjustment is reduced (never a real payment); the invoice is recalculated. */
class ReduceLegacyAdjustmentTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_an_adjustment_is_reduced(): void
    {
        $u = 'rd'.substr(md5(uniqid('', true)), 0, 6);
        $mk = fn (string $s) => User::query()->create(['email' => "$u$s@test.local", 'username' => "$u$s", 'first_name' => 'A', 'last_name' => 'B', 'password_hash' => bcrypt('x')]);
        [$student, $admin] = [$mk('s'), $mk('a')];
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $fee = FeeType::query()->create(['name' => "T $u", 'category' => 'TUITION', 'amount' => 585000, 'is_active' => true, 'student_type' => 'ALL']);
        $inv = DB::table('invoices')->insertGetId(['user_id' => $student->id, 'invoice_number' => "I-$u", 'fee_type_id' => $fee->id, 'amount' => 585000,
            'amount_paid' => 682500, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $adj = DB::table('payments')->insertGetId(['invoice_id' => $inv, 'amount' => 585000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u", 'status' => 'COMPLETED', 'paid_at' => now()]);
        $real = DB::table('payments')->insertGetId(['invoice_id' => $inv, 'amount' => 97500, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "R$u", 'status' => 'COMPLETED', 'paid_at' => now()]);

        $this->actingAs($admin, 'api')->postJson("/api/v1/fees/payment-checks/$adj/reduce", ['amount' => 487500, 'reason' => 'Credo-confirmed 97,500 already counted'])->assertOk();
        $this->assertEquals(487500, (float) DB::table('payments')->where('id', $adj)->value('amount'));
        $this->assertEquals(585000, (float) DB::table('invoices')->where('id', $inv)->value('amount_paid'));
        $this->actingAs($admin, 'api')->postJson("/api/v1/fees/payment-checks/$real/reduce", ['amount' => 1, 'reason' => 'not allowed here'])->assertStatus(422);
    }
}
