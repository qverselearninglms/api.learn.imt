<?php

namespace App\Modules\Progression\Support;

/**
 * Everything PromotionEngine needs to decide one student's outcome. Built by
 * PromotionDataGatherer from the database; the engine itself never touches
 * the database, so it can be unit-tested exhaustively (A47 §5).
 */
final class PromotionEngineInput
{
    public function __construct(
        public readonly bool $hasOpenStanding,
        public readonly string $studentStatus,
        public readonly ?string $registrationStatus,
        public readonly bool $missingResults,
        public readonly bool $withheldResult,
        public readonly ?float $gpa,
        public readonly ?float $cgpa,
        public readonly ?int $creditUnitsEarned,
        public readonly int $outstandingCarryoverUnits,
        public readonly int $sessionsSpent,
        public readonly int $maxSessionsAllowed,
        public readonly bool $isFinalLevel,
        /** Previous session's FINALIZED outcome for this student, if any. */
        public readonly ?string $previousOutcome,
        /** True when the previous REPEAT_LEVEL was itself driven by probation (probation_mode = REPEAT_LEVEL). */
        public readonly bool $previousRepeatWasProbationDriven,
        public readonly string $probationMode,
        public readonly float $probationCgpaBelow,
        public readonly float $withdrawCgpaBelow,
        public readonly ?int $maxOutstandingUnitsBeforeRepeat,
        /** Pre-resolved: the levels row with the smallest numeric_value greater than the current one, if any. */
        public readonly ?int $nextLevelId,
        public readonly string $financialStatus,
        public readonly ?string $outstandingAmount,
        /**
         * B25/brief item 9 — true for a SESSION-structured major program
         * (Certificate/Foundational-style), which has no per-student level
         * at all. A null $nextLevelId is then expected, not a mapping gap.
         */
        public readonly bool $hasNoLevelConcept = false,
    ) {
    }
}
