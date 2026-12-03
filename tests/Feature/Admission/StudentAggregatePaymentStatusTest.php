<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Production 2026-10-28 (PAY-2026-000006-CZQAPT): the applicant paid their
 * major program's own application fee, the stepper moved on, but the
 * Application Form card said "Application Fee Not Confirmed" — the student
 * aggregate only knew fees literally named "Application Fee".
 */
class StudentAggregatePaymentStatusTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_fee_paid_on_the_applicants_payment_stage_reads_as_paid(): void
    {
        $u = 'sa' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);

        AcademicSession::query()->update(['is_active' => false]);
        $session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addYear(), 'is_active' => true]);
        $major = MajorProgram::query()->create(['code' => strtoupper($u), 'name' => "Part-Time $u"]);
        AdmissionProgramChoice::query()->create(['user_id' => $user->id, 'session_id' => $session->id, 'major_program_id' => $major->id]);

        $programFee = FeeType::query()->create(['name' => "Part-Time Application $u", 'category' => 'APPLICATION', 'amount' => 50, 'is_active' => true, 'major_program_id' => $major->id]);
        AdmissionStepDefinition::query()->create([
            'group' => 'PROCESS', 'step_key' => "app_pay_$u", 'step_order' => 1, 'label' => 'Application Payment',
            'stage_type' => 'PAYMENT', 'config' => ['feeTypeId' => $programFee->id], 'is_active' => true, 'major_program_id' => $major->id,
        ]);

        // An old, unpaid generic "Application Fee" invoice the name lookup used to pick.
        $generic = FeeType::query()->firstOrCreate(['name' => 'Application Fee'], ['category' => 'APPLICATION', 'amount' => 10000, 'is_active' => true]);
        foreach ([[$generic, 10000, 0, 'PENDING'], [$programFee, 50, 50, 'PAID']] as $i => [$fee, $amount, $paid, $status]) {
            Invoice::query()->create([
                'user_id' => $user->id, 'invoice_number' => "INV-$u-$i", 'fee_type_id' => $fee->id,
                'amount' => $amount, 'amount_paid' => $paid, 'due_date' => now()->addWeek(), 'status' => $status, 'issued_by' => $user->id,
            ]);
        }

        $this->actingAs($user, 'api')->getJson('/api/v1/admission/student')->assertOk()
            ->assertJsonPath('data.application_payment_status', 'paid');

        // No payment stage for a category: the name lookup still answers.
        $this->actingAs($user, 'api')->getJson('/api/v1/admission/student')
            ->assertJsonPath('data.acceptance_payment_status', 'unpaid');
    }

    /** 2026-10-29: "Application fee not paid. Please pay ₦10,000 first." after paying the program's own ₦50 fee. */
    public function test_submitting_needs_exactly_the_fees_ahead_of_the_form_stage(): void
    {
        $u = 'fg' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);
        AcademicSession::query()->update(['is_active' => false]);
        $session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addYear(), 'is_active' => true]);
        $major = MajorProgram::query()->create(['code' => strtoupper($u), 'name' => "Part-Time $u"]);
        AdmissionProgramChoice::query()->create(['user_id' => $user->id, 'session_id' => $session->id, 'major_program_id' => $major->id]);

        $fee = FeeType::query()->create(['name' => "Part-Time Application $u", 'category' => 'APPLICATION', 'amount' => 50, 'is_active' => true, 'major_program_id' => $major->id]);
        foreach ([['PAYMENT', ['feeTypeId' => $fee->id]], ['FORM', []]] as $i => [$type, $config]) {
            AdmissionStepDefinition::query()->create([
                'group' => 'PROCESS', 'step_key' => "s{$i}_$u", 'step_order' => $i + 1, 'label' => $type,
                'stage_type' => $type, 'config' => $config, 'is_active' => true, 'major_program_id' => $major->id,
            ]);
        }
        $invoice = Invoice::query()->create([
            'user_id' => $user->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $fee->id,
            'amount' => 50, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $user->id,
        ]);
        $gate = app(\App\Modules\Admission\Services\AdmissionStageProgressService::class);

        try {
            $gate->assertFeesPaidBefore($user, 'FORM');
            $this->fail('An unpaid fee ahead of the form must block submission.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame("FEE_NOT_PAID: Part-Time Application $u not paid. Please pay ₦50.00 first.", $e->getMessage());
        }

        $invoice->update(['amount_paid' => 50, 'status' => 'PAID']);
        $this->assertTrue($gate->assertFeesPaidBefore($user, 'FORM'));
    }
}
