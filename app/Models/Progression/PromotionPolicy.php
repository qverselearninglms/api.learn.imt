<?php

namespace App\Models\Progression;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\Payment\FeeType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionPolicy extends ApiModel
{
    protected $table = 'promotion_policies';

    protected $casts = [
        'probation_cgpa_below' => 'decimal:2',
        'withdraw_cgpa_below' => 'decimal:2',
        'block_registration_on_prior_debt' => 'boolean',
        // Deprecated 2026-11-24 (two-phase progression): ignored by readiness, kept for compatibility.
        'require_published_results_before_next_semester' => 'boolean',
        'exam_clearance_enabled' => 'boolean',
        'exam_min_tuition_percent' => 'integer',
        'exam_lms_lock_enabled' => 'boolean',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function carryoverFeeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class, 'carryover_fee_type_id');
    }

    /** One row per major program; created on demand with the contract's placeholder defaults. */
    public static function forMajorProgram(int $majorProgramId): self
    {
        return self::query()->firstOrCreate(
            ['major_program_id' => $majorProgramId],
            [
                'probation_cgpa_below' => 1.50,
                'withdraw_cgpa_below' => 1.00,
                'probation_mode' => 'PROMOTE_ON_PROBATION',
                'max_extra_sessions' => 2,
                'retake_policy' => 'COUNT_ALL_ATTEMPTS',
                'elective_failure_mode' => 'RETAKE_SAME',
                'max_credit_units_per_semester' => 24,
                'min_credit_units_per_semester' => 15,
                // 2026-11-24: optional, default off (product owner decision, two-phase progression).
                'block_registration_on_prior_debt' => false,
                'require_published_results_before_next_semester' => false,
                'exam_clearance_enabled' => true,
                'exam_min_tuition_percent' => 50,
                'exam_lms_lock_enabled' => false,
            ]
        );
    }
}
