<?php

namespace Tests\Feature\ExamClearance;

use App\Models\Progression\StudentSessionStanding;
use App\Modules\ExamClearance\Services\ExamClearanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Exam clearance rule against real invoices / fee types / standings (README "Exam clearance"). */
class ExamClearanceServiceTest extends TestCase
{
    use BuildsExamClearanceWorld;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function service(): ExamClearanceService
    {
        return app(ExamClearanceService::class);
    }

    public function test_first_semester_part_payment_threshold(): void
    {
        $s49 = $this->makeStudent();
        $this->invoice($s49, 100000, 49000);
        $s50 = $this->makeStudent();
        $this->invoice($s50, 100000, 50000);

        $rows = $this->service()->evaluateMany($this->first, [$s49->id, $s50->id]);

        self::assertSame('NOT_CLEARED', $rows[$s49->id]['status']);
        self::assertFalse($rows[$s49->id]['semester']['is_last_in_session']);
        self::assertSame('1000.00', $rows[$s49->id]['amount_to_clear']);
        self::assertSame('CLEARED', $rows[$s50->id]['status']);
        self::assertSame('PART_PAYMENT', $rows[$s50->id]['rule']);
    }

    public function test_last_semester_needs_full_payment(): void
    {
        $s99 = $this->makeStudent();
        $this->invoice($s99, 100000, 99000);
        $s100 = $this->makeStudent();
        $this->invoice($s100, 100000, 100000);

        $rows = $this->service()->evaluateMany($this->second, [$s99->id, $s100->id]);

        self::assertTrue($rows[$s99->id]['semester']['is_last_in_session']);
        self::assertSame('NOT_CLEARED', $rows[$s99->id]['status']);
        self::assertSame('TUITION_NOT_FULLY_PAID', $rows[$s99->id]['reasons'][0]['code']);
        self::assertSame('CLEARED', $rows[$s100->id]['status']);
    }

    public function test_prior_session_tuition_balance_blocks_both_semesters(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 100000);
        $this->invoice($student, 80000, 70000, $this->priorSession);

        foreach ([$this->first, $this->second] as $semester) {
            $row = $this->service()->forStudent($student, $semester);
            self::assertSame('NOT_CLEARED', $row['status']);
            self::assertSame('PRIOR_TUITION_OUTSTANDING', $row['reasons'][0]['code']);
            self::assertSame($this->priorSession->name, $row['prior_outstanding'][0]['session_name']);
            self::assertSame('10000.00', $row['amount_to_clear']);
        }
    }

    public function test_waived_invoices_count_as_paid(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 0, null, 'WAIVED');
        $this->invoice($student, 80000, 0, $this->priorSession, 'WAIVED');

        self::assertSame('CLEARED', $this->service()->forStudent($student, $this->second)['status']);
    }

    public function test_cancelled_invoices_are_ignored(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 100000);
        $this->invoice($student, 80000, 0, $this->priorSession, 'CANCELLED');

        self::assertSame('CLEARED', $this->service()->forStudent($student, $this->second)['status']);
    }

    public function test_no_applicable_tuition_is_cleared_no_tuition_due(): void
    {
        $this->tuition->update(['is_active' => false]);
        $student = $this->makeStudent();

        $row = $this->service()->forStudent($student, $this->first);
        self::assertSame('CLEARED', $row['status']);
        self::assertSame('NO_TUITION_DUE', $row['reasons'][0]['code']);
    }

    public function test_applicable_fee_type_without_invoice_is_tuition_invoice_missing(): void
    {
        $student = $this->makeStudent();

        $row = $this->service()->forStudent($student, $this->first);
        self::assertSame('NOT_CLEARED', $row['status']);
        self::assertSame('TUITION_INVOICE_MISSING', $row['reasons'][0]['code']);
        self::assertSame('50000.00', $row['amount_to_clear']);
    }

    public function test_fee_type_for_another_level_uses_the_session_standing_level(): void
    {
        $level200 = \App\Models\Academic\Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $student = $this->makeStudent();
        // Phase 1 put the student at 200L in this session; the 100L fee type no longer applies.
        StudentSessionStanding::query()->create([
            'student_id' => $student->id, 'academic_session_id' => $this->session->id, 'program_id' => $this->program->id,
            'level_id' => $level200->id, 'registration_status' => 'NOT_REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
        ]);

        $row = $this->service()->forStudent($student, $this->first);
        self::assertSame('CLEARED', $row['status']);
        self::assertSame($level200->name, $row['student']['level']);
    }

    public function test_a_session_less_invoice_raised_during_the_session_belongs_to_it(): void
    {
        $student = $this->makeStudent();
        $invoice = $this->invoice($student, 100000, 60000);
        $invoice->forceFill(['session_id' => null, 'created_at' => '2025-10-01 10:00:00'])->save();

        $row = $this->service()->forStudent($student, $this->first);
        self::assertSame('CLEARED', $row['status']);
        self::assertSame('100000.00', $row['session_tuition']['amount']);
    }

    public function test_policy_off_is_not_applicable_and_custom_threshold_applies(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 60000);

        $this->setPolicy(['exam_min_tuition_percent' => 70]);
        self::assertSame('NOT_CLEARED', $this->service()->forStudent($student, $this->first)['status']);
        self::assertSame('10000.00', $this->service()->forStudent($student, $this->first)['amount_to_clear']);

        $this->setPolicy(['exam_clearance_enabled' => false]);
        self::assertSame('NOT_APPLICABLE', $this->service()->forStudent($student, $this->first)['status']);
    }

    public function test_listing_counts_and_filters_without_n_plus_one(): void
    {
        $cleared = $this->makeStudent();
        $this->invoice($cleared, 100000, 100000);
        $owing = $this->makeStudent();
        $this->invoice($owing, 100000, 0);
        $this->makeStudent(enrol: false); // not enrolled: not listed

        $filters = ['major_program_ids' => [$this->mp->id]];
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $list = $this->service()->listForSemester($this->first, $filters, 1, 20);
        $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        self::assertSame(2, $list['meta']['total']);
        self::assertSame(['cleared' => 1, 'not_cleared' => 1, 'overridden' => 0, 'not_applicable' => 0], $list['summary']);
        self::assertLessThan(20, $queries);

        $only = $this->service()->listForSemester($this->first, $filters + ['status' => 'NOT_CLEARED'], 1, 20);
        self::assertSame([$owing->id], array_column(array_column($only['data'], 'student'), 'id'));
        self::assertSame(1, $only['summary']['cleared']);
    }

    public function test_new_only_fee_type_does_not_apply_to_a_returning_student(): void
    {
        $this->tuition->update(['student_type' => 'NEW']);
        $student = $this->makeStudent();

        self::assertSame('CLEARED', $this->service()->forStudent($student, $this->first)['status']);
    }
}
