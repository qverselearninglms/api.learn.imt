<?php

namespace Tests\Unit\ExamClearance;

use App\Modules\ExamClearance\Services\ExamClearanceLmsSyncService;
use App\Modules\ExamClearance\Support\ClearanceRule;
use PHPUnit\Framework\TestCase;

/** The pure exam clearance rule — docs/two-phase-progression/README.md "Exam clearance". */
class ClearanceRuleTest extends TestCase
{
    private const POLICY = ['enabled' => true, 'min_percent' => 50, 'lms_lock' => true];

    private static function inv(float $amount, float $paid, string $status = 'PARTIALLY_PAID', int $id = 1): array
    {
        return ['id' => $id, 'invoice_number' => "INV-$id", 'fee_type' => 'Tuition Fee', 'session_name' => '2025/2026', 'amount' => (string) $amount, 'amount_paid' => (string) $paid, 'status' => $status];
    }

    public function test_first_semester_needs_the_minimum_percent(): void
    {
        $below = ClearanceRule::evaluate(self::POLICY, false, [self::inv(100000, 49000)], [], [], false);
        self::assertSame('NOT_CLEARED', $below['status']);
        self::assertSame('PART_PAYMENT', $below['rule']);
        self::assertSame('PART_PAYMENT_BELOW_MINIMUM', $below['reasons'][0]['code']);
        self::assertSame('1000.00', $below['amount_to_clear']);
        self::assertTrue($below['lms_locked']);

        $at = ClearanceRule::evaluate(self::POLICY, false, [self::inv(100000, 50000)], [], [], false);
        self::assertSame('CLEARED', $at['status']);
        self::assertSame(50.0, $at['paid_percent']);
        self::assertSame('0.00', $at['amount_to_clear']);
        self::assertFalse($at['lms_locked']);
    }

    public function test_last_semester_needs_full_payment(): void
    {
        $short = ClearanceRule::evaluate(self::POLICY, true, [self::inv(100000, 99000)], [], [], false);
        self::assertSame('NOT_CLEARED', $short['status']);
        self::assertSame('FULL_PAYMENT', $short['rule']);
        self::assertSame(100, $short['required_percent']);
        self::assertSame('TUITION_NOT_FULLY_PAID', $short['reasons'][0]['code']);
        self::assertSame('1000.00', $short['amount_to_clear']);

        $full = ClearanceRule::evaluate(self::POLICY, true, [self::inv(100000, 100000, 'PAID')], [], [], false);
        self::assertSame('CLEARED', $full['status']);
    }

    public function test_prior_session_balance_blocks_either_semester_and_adds_to_amount_to_clear(): void
    {
        $prior = [self::inv(80000, 60000, 'PARTIALLY_PAID', 9)];
        foreach ([false, true] as $isLast) {
            $r = ClearanceRule::evaluate(self::POLICY, $isLast, [self::inv(100000, 100000, 'PAID')], $prior, [], false);
            self::assertSame('NOT_CLEARED', $r['status']);
            self::assertSame('PRIOR_TUITION_OUTSTANDING', $r['reasons'][0]['code']);
            self::assertSame('20000.00', $r['prior_outstanding'][0]['balance']);
            self::assertSame('20000.00', $r['amount_to_clear']);
        }

        // Prior balance + shortfall to the threshold.
        $both = ClearanceRule::evaluate(self::POLICY, false, [self::inv(195000, 50000)], $prior, [], false);
        self::assertSame(number_format(20000 + (97500 - 50000), 2, '.', ''), $both['amount_to_clear']);
    }

    public function test_waived_counts_as_paid(): void
    {
        $r = ClearanceRule::evaluate(self::POLICY, true, [self::inv(100000, 0, 'WAIVED')], [self::inv(50000, 0, 'WAIVED', 2)], [], false);
        self::assertSame('CLEARED', $r['status']);
        self::assertSame([], $r['prior_outstanding']);
        self::assertSame('100000.00', $r['session_tuition']['paid']);
    }

    public function test_no_tuition_due_is_cleared(): void
    {
        $r = ClearanceRule::evaluate(self::POLICY, false, [], [], [], false);
        self::assertSame('CLEARED', $r['status']);
        self::assertSame('NO_TUITION_DUE', $r['reasons'][0]['code']);
    }

    public function test_applicable_fee_type_without_invoice_is_not_cleared(): void
    {
        $r = ClearanceRule::evaluate(self::POLICY, false, [], [], [['id' => 3, 'name' => 'Tuition Fee', 'amount' => '195000.00']], false);
        self::assertSame('NOT_CLEARED', $r['status']);
        self::assertSame('TUITION_INVOICE_MISSING', $r['reasons'][0]['code']);
        self::assertSame('195000.00', $r['session_tuition']['amount']);
        self::assertSame('97500.00', $r['amount_to_clear']);
    }

    public function test_override_and_policy_off(): void
    {
        $over = ClearanceRule::evaluate(self::POLICY, false, [self::inv(100000, 0, 'PENDING')], [], [], true);
        self::assertSame('OVERRIDDEN', $over['status']);
        self::assertSame('0.00', $over['amount_to_clear']);
        self::assertFalse($over['lms_locked']);
        self::assertTrue(ClearanceRule::allowsExam($over['status']));

        $off = ClearanceRule::evaluate(['enabled' => false, 'min_percent' => 50, 'lms_lock' => true], false, [self::inv(100000, 0, 'PENDING')], [], [], false);
        self::assertSame('NOT_APPLICABLE', $off['status']);
        self::assertFalse($off['lms_locked']);
    }

    public function test_custom_threshold_rounds_the_needed_amount_up_to_the_kobo(): void
    {
        $r = ClearanceRule::evaluate(['enabled' => true, 'min_percent' => 33, 'lms_lock' => false], false, [self::inv(100000.01, 0, 'PENDING')], [], [], false);
        // 33 % of 10 000 001 kobo = 3 300 000.33 → 3 300 001 kobo.
        self::assertSame('33000.01', $r['amount_to_clear']);
        self::assertFalse($r['lms_locked']);
    }

    public function test_moodle_access_errors_name_the_function_to_enable(): void
    {
        $msg = ExamClearanceLmsSyncService::explain('Moodle API call [core_group_create_groups] returned an error: Access control exception');
        self::assertStringContainsString('enable the web-service function core_group_create_groups', $msg);
        self::assertSame('Moodle API call [core_group_get_course_groups] failed with HTTP 500.', ExamClearanceLmsSyncService::explain('Moodle API call [core_group_get_course_groups] failed with HTTP 500.'));
    }
}
