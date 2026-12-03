<?php

namespace App\Modules\Progression\Services;

use App\Modules\Progression\Support\PromotionEngineInput;
use App\Modules\Progression\Support\PromotionEngineResult;

/**
 * Session promotion (A47) §5 — the outcome engine. A pure function of
 * (student data, policy): no database access, so every rule can be
 * unit-tested exhaustively. Rules are applied in order; the first match
 * wins. Statuses excluded from evaluation (§5.2/§5.6/§5.7) never reach
 * GPA/CGPA-dependent rules.
 */
class PromotionEngine
{
    private const STATUS_EXCLUDED = ['SUSPENDED', 'RUSTICATED', 'DEFERRED'];
    private const STATUS_TERMINAL = ['WITHDRAWN', 'GRADUATED'];

    public function decide(PromotionEngineInput $in): PromotionEngineResult
    {
        // 1. No OPEN standing in the source session.
        if (! $in->hasOpenStanding) {
            return new PromotionEngineResult('NOT_EVALUATED', 'NONE', ['NO_OPEN_STANDING']);
        }

        // 2. Excluded / terminal student status.
        if (in_array($in->studentStatus, self::STATUS_EXCLUDED, true)) {
            return new PromotionEngineResult('NOT_EVALUATED', 'SAME', ['STATUS_EXCLUDED']);
        }
        if (in_array($in->studentStatus, self::STATUS_TERMINAL, true)) {
            return new PromotionEngineResult('NOT_EVALUATED', 'NONE', ['STATUS_EXCLUDED']);
        }

        // 3. Not registered in the session.
        if ($in->registrationStatus !== 'REGISTERED') {
            return new PromotionEngineResult('NOT_EVALUATED', 'SAME', ['NOT_REGISTERED_IN_SESSION']);
        }

        // 4. Missing or withheld results.
        if ($in->missingResults || $in->withheldResult) {
            $codes = [];
            if ($in->missingResults) {
                $codes[] = 'MISSING_RESULTS';
            }
            if ($in->withheldResult) {
                $codes[] = 'WITHHELD_RESULT';
            }

            return new PromotionEngineResult('WITHHELD', 'SAME', $codes);
        }

        $exceptions = [];

        // 6. Exceeded maximum sessions allowed, with outstanding units.
        if ($in->sessionsSpent > $in->maxSessionsAllowed && $in->outstandingCarryoverUnits > 0) {
            return new PromotionEngineResult('ADVISED_TO_WITHDRAW', 'SAME', ['EXCEEDED_MAX_DURATION']);
        }

        // 7. Below withdraw threshold after a probation-driven prior outcome.
        $priorWasProbationDriven = $in->previousOutcome === 'PROMOTED_ON_PROBATION'
            || ($in->previousOutcome === 'REPEAT_LEVEL' && $in->previousRepeatWasProbationDriven);
        if ($in->cgpa !== null && $in->cgpa < $in->withdrawCgpaBelow && $priorWasProbationDriven) {
            return new PromotionEngineResult('ADVISED_TO_WITHDRAW', 'SAME', []);
        }

        // 8. Final level.
        if ($in->isFinalLevel) {
            if ($in->outstandingCarryoverUnits === 0) {
                return new PromotionEngineResult('GRADUATING', 'NONE', []);
            }

            return new PromotionEngineResult('SPILLOVER', 'SAME', []);
        }

        // 9. Probation.
        if ($in->cgpa !== null && $in->cgpa < $in->probationCgpaBelow) {
            if ($in->probationMode === 'REPEAT_LEVEL') {
                return new PromotionEngineResult('REPEAT_LEVEL', 'SAME', $exceptions);
            }

            return $this->promoted('PROMOTED_ON_PROBATION', $in, $exceptions);
        }

        // 10. Too many outstanding units to promote with carryover.
        if ($in->maxOutstandingUnitsBeforeRepeat !== null && $in->outstandingCarryoverUnits > $in->maxOutstandingUnitsBeforeRepeat) {
            return new PromotionEngineResult('REPEAT_LEVEL', 'SAME', $exceptions);
        }

        // 11. Promote, with or without carryover.
        if ($in->outstandingCarryoverUnits > 0) {
            return $this->promoted('PROMOTED_WITH_CARRYOVER', $in, $exceptions);
        }

        return $this->promoted('PROMOTED', $in, $exceptions);
    }

    /** @param list<string> $exceptions */
    private function promoted(string $outcome, PromotionEngineInput $in, array $exceptions): PromotionEngineResult
    {
        if ($in->nextLevelId === null && ! $in->hasNoLevelConcept) {
            $exceptions[] = 'LEVEL_MAPPING_NOT_FOUND';
        }

        return new PromotionEngineResult($outcome, 'NEXT', $exceptions);
    }
}
