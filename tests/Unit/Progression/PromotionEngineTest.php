<?php

namespace Tests\Unit\Progression;

use App\Modules\Progression\Services\PromotionEngine;
use App\Modules\Progression\Support\PromotionEngineInput;
use PHPUnit\Framework\TestCase;

/** Session promotion (A47) §5 — the outcome engine, rule by rule, in evaluation order. */
class PromotionEngineTest extends TestCase
{
    private PromotionEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new PromotionEngine();
    }

    private function baseInput(array $overrides = []): PromotionEngineInput
    {
        $defaults = [
            'hasOpenStanding' => true,
            'studentStatus' => 'ACTIVE',
            'registrationStatus' => 'REGISTERED',
            'missingResults' => false,
            'withheldResult' => false,
            'gpa' => 4.0,
            'cgpa' => 4.0,
            'creditUnitsEarned' => 21,
            'outstandingCarryoverUnits' => 0,
            'sessionsSpent' => 1,
            'maxSessionsAllowed' => 6,
            'isFinalLevel' => false,
            'previousOutcome' => null,
            'previousRepeatWasProbationDriven' => false,
            'probationMode' => 'PROMOTE_ON_PROBATION',
            'probationCgpaBelow' => 1.50,
            'withdrawCgpaBelow' => 1.00,
            'maxOutstandingUnitsBeforeRepeat' => null,
            'nextLevelId' => 2,
            'financialStatus' => 'CLEARED',
            'outstandingAmount' => null,
        ];

        return new PromotionEngineInput(...array_merge($defaults, $overrides));
    }

    public function test_rule_1_no_open_standing(): void
    {
        $result = $this->engine->decide($this->baseInput(['hasOpenStanding' => false]));

        self::assertSame('NOT_EVALUATED', $result->outcome);
        self::assertSame('NONE', $result->levelStrategy);
        self::assertSame(['NO_OPEN_STANDING'], $result->exceptionCodes);
    }

    public function test_rule_2_excluded_status_keeps_current_level(): void
    {
        $result = $this->engine->decide($this->baseInput(['studentStatus' => 'DEFERRED']));

        self::assertSame('NOT_EVALUATED', $result->outcome);
        self::assertSame('SAME', $result->levelStrategy);
        self::assertSame(['STATUS_EXCLUDED'], $result->exceptionCodes);
    }

    public function test_rule_2_terminal_status_has_no_next_level(): void
    {
        $result = $this->engine->decide($this->baseInput(['studentStatus' => 'WITHDRAWN']));

        self::assertSame('NOT_EVALUATED', $result->outcome);
        self::assertSame('NONE', $result->levelStrategy);
    }

    public function test_rule_3_not_registered(): void
    {
        $result = $this->engine->decide($this->baseInput(['registrationStatus' => 'NOT_REGISTERED']));

        self::assertSame('NOT_EVALUATED', $result->outcome);
        self::assertSame(['NOT_REGISTERED_IN_SESSION'], $result->exceptionCodes);
    }

    public function test_rule_4_missing_results_withheld(): void
    {
        $result = $this->engine->decide($this->baseInput(['missingResults' => true, 'withheldResult' => true]));

        self::assertSame('WITHHELD', $result->outcome);
        self::assertSame('SAME', $result->levelStrategy);
        self::assertSame(['MISSING_RESULTS', 'WITHHELD_RESULT'], $result->exceptionCodes);
    }

    public function test_rule_6_exceeded_max_duration_with_outstanding_units(): void
    {
        $result = $this->engine->decide($this->baseInput(['sessionsSpent' => 7, 'maxSessionsAllowed' => 6, 'outstandingCarryoverUnits' => 3]));

        self::assertSame('ADVISED_TO_WITHDRAW', $result->outcome);
        self::assertSame(['EXCEEDED_MAX_DURATION'], $result->exceptionCodes);
    }

    public function test_rule_6_exceeded_max_duration_but_no_outstanding_units_does_not_withdraw(): void
    {
        $result = $this->engine->decide($this->baseInput(['sessionsSpent' => 7, 'maxSessionsAllowed' => 6, 'outstandingCarryoverUnits' => 0]));

        self::assertNotSame('ADVISED_TO_WITHDRAW', $result->outcome);
    }

    public function test_rule_7_withdraw_below_threshold_after_probation(): void
    {
        $result = $this->engine->decide($this->baseInput(['cgpa' => 0.90, 'withdrawCgpaBelow' => 1.00, 'previousOutcome' => 'PROMOTED_ON_PROBATION']));

        self::assertSame('ADVISED_TO_WITHDRAW', $result->outcome);
    }

    public function test_rule_7_low_cgpa_without_prior_probation_does_not_withdraw(): void
    {
        $result = $this->engine->decide($this->baseInput(['cgpa' => 0.90, 'withdrawCgpaBelow' => 1.00, 'previousOutcome' => null]));

        self::assertNotSame('ADVISED_TO_WITHDRAW', $result->outcome);
    }

    public function test_rule_7_repeat_level_driven_by_probation_counts_as_prior_probation(): void
    {
        $result = $this->engine->decide($this->baseInput([
            'cgpa' => 0.90, 'withdrawCgpaBelow' => 1.00,
            'previousOutcome' => 'REPEAT_LEVEL', 'previousRepeatWasProbationDriven' => true,
        ]));

        self::assertSame('ADVISED_TO_WITHDRAW', $result->outcome);
    }

    public function test_rule_8_final_level_graduating_with_no_outstanding_units(): void
    {
        $result = $this->engine->decide($this->baseInput(['isFinalLevel' => true, 'outstandingCarryoverUnits' => 0]));

        self::assertSame('GRADUATING', $result->outcome);
        self::assertSame('NONE', $result->levelStrategy);
    }

    public function test_rule_8_final_level_spillover_with_outstanding_units(): void
    {
        $result = $this->engine->decide($this->baseInput(['isFinalLevel' => true, 'outstandingCarryoverUnits' => 3]));

        self::assertSame('SPILLOVER', $result->outcome);
        self::assertSame('SAME', $result->levelStrategy);
    }

    public function test_rule_9_probation_promote_mode(): void
    {
        $result = $this->engine->decide($this->baseInput(['cgpa' => 1.20, 'probationCgpaBelow' => 1.50, 'probationMode' => 'PROMOTE_ON_PROBATION']));

        self::assertSame('PROMOTED_ON_PROBATION', $result->outcome);
        self::assertSame('NEXT', $result->levelStrategy);
    }

    public function test_rule_9_probation_repeat_mode(): void
    {
        $result = $this->engine->decide($this->baseInput(['cgpa' => 1.20, 'probationCgpaBelow' => 1.50, 'probationMode' => 'REPEAT_LEVEL']));

        self::assertSame('REPEAT_LEVEL', $result->outcome);
        self::assertSame('SAME', $result->levelStrategy);
    }

    public function test_rule_10_too_many_outstanding_units_forces_repeat(): void
    {
        $result = $this->engine->decide($this->baseInput(['outstandingCarryoverUnits' => 12, 'maxOutstandingUnitsBeforeRepeat' => 9]));

        self::assertSame('REPEAT_LEVEL', $result->outcome);
    }

    public function test_rule_11_promoted_with_carryover(): void
    {
        $result = $this->engine->decide($this->baseInput(['outstandingCarryoverUnits' => 3]));

        self::assertSame('PROMOTED_WITH_CARRYOVER', $result->outcome);
        self::assertSame('NEXT', $result->levelStrategy);
    }

    public function test_rule_11_promoted_clean(): void
    {
        $result = $this->engine->decide($this->baseInput());

        self::assertSame('PROMOTED', $result->outcome);
        self::assertSame('NEXT', $result->levelStrategy);
        self::assertSame([], $result->exceptionCodes);
    }

    public function test_missing_level_mapping_flags_exception_on_a_promoting_outcome(): void
    {
        $result = $this->engine->decide($this->baseInput(['nextLevelId' => null]));

        self::assertSame('PROMOTED', $result->outcome);
        self::assertSame(['LEVEL_MAPPING_NOT_FOUND'], $result->exceptionCodes);
    }

    /** A deferred student with otherwise-failing grades: status exclusion wins before anything else is even considered. */
    public function test_deferred_student_with_failing_grades_is_excluded_not_repeated(): void
    {
        $result = $this->engine->decide($this->baseInput([
            'studentStatus' => 'DEFERRED', 'cgpa' => 0.50, 'outstandingCarryoverUnits' => 20,
        ]));

        self::assertSame('NOT_EVALUATED', $result->outcome);
        self::assertSame(['STATUS_EXCLUDED'], $result->exceptionCodes);
    }

    /** A final-year student on probation: final-level rules (8) win over probation rules (9) since they run first. */
    public function test_final_year_student_on_probation_uses_final_level_rules_not_probation(): void
    {
        $result = $this->engine->decide($this->baseInput([
            'isFinalLevel' => true, 'cgpa' => 1.20, 'probationCgpaBelow' => 1.50, 'outstandingCarryoverUnits' => 4,
        ]));

        self::assertSame('SPILLOVER', $result->outcome);
    }
}
