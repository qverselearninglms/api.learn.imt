<?php

namespace Tests\Feature\Fee;

use App\Models\Admission\AdmissionStepDefinition;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-28: a fee type created by mistake that already has invoices and
 * payments: move them to the right fee type (merging where the person already
 * has that one), then delete it.
 */
class FeeTypeTransferTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'ft'.substr(md5(uniqid('', true)), 0, 6);
    }

    private function user(?string $role = null): User
    {
        $this->n++;
        $user = User::query()->create(['email' => "{$this->u}{$this->n}@test.local", 'username' => "{$this->u}{$this->n}", 'first_name' => 'A', 'last_name' => 'B', 'password_hash' => bcrypt('x')]);
        if ($role !== null) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);
        }

        return $user;
    }

    private function invoice(User $u, FeeType $f, float $amount, float $paid, User $by): Invoice
    {
        $inv = Invoice::query()->create(['user_id' => $u->id, 'invoice_number' => "INV-{$this->u}-".(++$this->n), 'fee_type_id' => $f->id, 'amount' => $amount, 'amount_paid' => $paid,
            'due_date' => now(), 'status' => $paid >= $amount ? 'PAID' : ($paid > 0 ? 'PARTIALLY_PAID' : 'PENDING'), 'issued_by' => $by->id]);
        if ($paid > 0) {
            Payment::query()->create(['invoice_id' => $inv->id, 'amount' => $paid, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "R{$this->u}{$this->n}",
                'status' => 'COMPLETED', 'paid_at' => now(), 'is_test_mode' => false]);
        }

        return $inv;
    }

    public function test_records_move_merge_and_the_wrong_fee_type_is_deleted(): void
    {
        $admin = $this->user('super_admin');
        $wrong = FeeType::query()->create(['name' => "Wrong {$this->u}", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => false, 'student_type' => 'ALL']);
        $right = FeeType::query()->create(['name' => "Right {$this->u}", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL']);
        $a = $this->user();
        $b = $this->user();
        $moved = $this->invoice($a, $wrong, 195000, 97500, $admin);
        $bWrong = $this->invoice($b, $wrong, 195000, 97500, $admin);
        $bRight = $this->invoice($b, $right, 195000, 97500, $admin);
        $step = AdmissionStepDefinition::query()->create(['group' => 'PROCESS', 'step_key' => "pay_{$this->u}", 'step_order' => 1, 'label' => 'Tuition',
            'stage_type' => 'PAYMENT', 'config' => ['feeTypeId' => $wrong->id], 'is_active' => true]);

        $this->actingAs($admin, 'api')->getJson("/api/v1/fees/types/{$wrong->id}/transfer-preview?toFeeTypeId={$right->id}")->assertOk()
            ->assertJsonPath('data.invoices', 2)->assertJsonPath('data.merges', 1)->assertJsonPath('data.admissionSteps', 1);

        $this->actingAs($admin, 'api')->postJson("/api/v1/fees/types/{$wrong->id}/transfer", ['toFeeTypeId' => $right->id, 'deleteAfter' => true])->assertOk()
            ->assertJsonPath('data.moved', 1)->assertJsonPath('data.merged', 1)->assertJsonPath('data.deleted', true);

        $this->assertSame($right->id, (int) $moved->fresh()->fee_type_id);
        $this->assertNull(Invoice::query()->find($bWrong->id));
        $bRight = $bRight->fresh();
        $this->assertSame([195000.0, 'PAID'], [(float) $bRight->amount_paid, $bRight->status], 'both halves now on one invoice');
        $this->assertSame(2, Payment::query()->where('invoice_id', $bRight->id)->count());
        $this->assertSame($right->id, (int) $step->fresh()->config['feeTypeId']);
        $this->assertNull(FeeType::query()->find($wrong->id));
    }

    public function test_only_a_super_admin_moves_records(): void
    {
        $wrong = FeeType::query()->create(['name' => "W {$this->u}", 'category' => 'OTHER', 'amount' => 1, 'is_active' => false, 'student_type' => 'ALL']);
        $right = FeeType::query()->create(['name' => "R {$this->u}", 'category' => 'OTHER', 'amount' => 1, 'is_active' => true, 'student_type' => 'ALL']);
        $this->actingAs($this->user('admin'), 'api')->postJson("/api/v1/fees/types/{$wrong->id}/transfer", ['toFeeTypeId' => $right->id])->assertForbidden();
    }
}
