<?php

namespace Tests\Feature\Fee;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-11-25: every payment belongs to an academic session: the one whose
 * dates contain the payment date (for the payer's major program), else the
 * invoice's; an admin can set it by hand. Dates are in 2040 so nothing else
 * in the database overlaps.
 */
class PaymentSessionTest extends TestCase
{
    use DatabaseTransactions;

    private User $sa;

    private AcademicSession $first;

    private AcademicSession $second;

    private int $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'ps'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'S', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->sa->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->first = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => '2040-01-01', 'end_date' => '2040-12-31', 'is_active' => false, 'major_program_id' => $mp->id]);
        $this->second = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => '2041-01-01', 'end_date' => '2041-12-31', 'is_active' => false, 'major_program_id' => $mp->id]);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $user = User::query()->create(['email' => "st$u@test.local", 'username' => "st$u", 'first_name' => 'S', 'last_name' => 'T', 'password_hash' => bcrypt('x')]);
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2040-01-01', 'status' => 'ACTIVE']);

        $fee = FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 1000, 'is_active' => true]);
        // Billed for the second session, but paid early (during the first).
        $this->invoiceId = Invoice::query()->create(['user_id' => $user->id, 'student_id' => $student->id, 'session_id' => $this->second->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $fee->id,
            'amount' => 1000, 'amount_paid' => 0, 'due_date' => '2041-02-01', 'status' => 'PENDING', 'issued_by' => $this->sa->id])->id;
    }

    private function pay(string $paidAt): Payment
    {
        return Payment::query()->create(['invoice_id' => $this->invoiceId, 'amount' => 500, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => 'PS-'.uniqid(), 'status' => 'COMPLETED', 'paid_at' => $paidAt, 'is_test_mode' => false]);
    }

    public function test_a_payment_belongs_to_the_session_its_date_falls_in(): void
    {
        $p = $this->pay('2040-06-15 10:00:00');
        $this->assertSame($this->first->id, (int) $p->session_id, 'by date, not the invoice');
        $this->assertSame('PAYMENT_DATE', $p->session_source);

        // Its date corrected later: the session follows.
        $p->update(['paid_at' => '2041-03-01 10:00:00']);
        $this->assertSame($this->second->id, (int) $p->fresh()->session_id);
    }

    public function test_a_date_in_no_session_falls_back_to_the_invoices_session(): void
    {
        $p = $this->pay('2039-06-15 10:00:00');
        $this->assertSame($this->second->id, (int) $p->session_id);
        $this->assertSame('INVOICE', $p->session_source);
    }

    public function test_an_admin_sets_the_session_by_hand_and_can_hand_it_back(): void
    {
        $p = $this->pay('2040-06-15 10:00:00');

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/session", ['sessionId' => $this->second->id])
            ->assertOk()->assertJsonPath('data.session.id', $this->second->id)->assertJsonPath('data.sessionSource', 'ADMIN');
        $p->refresh()->update(['paid_at' => '2040-07-01 10:00:00']);
        $this->assertSame($this->second->id, (int) $p->fresh()->session_id, 'an admin choice is kept');

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/{$p->id}/session", ['sessionId' => null])
            ->assertOk()->assertJsonPath('data.session.id', $this->first->id)->assertJsonPath('data.sessionSource', 'PAYMENT_DATE');
    }

    public function test_the_payments_report_filters_by_the_payments_session(): void
    {
        $this->pay('2040-06-15 10:00:00');
        $this->pay('2041-06-15 10:00:00');

        $rows = $this->actingAs($this->sa, 'api')->getJson("/api/v1/fees/reports/payments-by-category?status=ALL&sessionId={$this->first->id}")->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame($this->first->name, $rows[0]['session']);
    }
}
