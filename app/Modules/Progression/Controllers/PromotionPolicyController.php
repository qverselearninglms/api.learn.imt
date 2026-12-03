<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Progression\PromotionPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionPolicyController extends ProgressionBaseController
{
    public function show(Request $request, int $majorProgramId): JsonResponse
    {
        $user = $this->need($request, 'progression.policy.view');
        $this->assertMajorProgramInScope($user, $majorProgramId);

        $policy = PromotionPolicy::forMajorProgram($majorProgramId);

        return response()->json(['data' => $this->serialize($policy)]);
    }

    public function update(Request $request, int $majorProgramId): JsonResponse
    {
        $user = $this->need($request, 'progression.policy.manage');
        $this->assertMajorProgramInScope($user, $majorProgramId);

        $data = $request->validate([
            'probation_cgpa_below' => ['sometimes', 'numeric', 'between:0,5'],
            'withdraw_cgpa_below' => ['sometimes', 'numeric', 'between:0,5'],
            'probation_mode' => ['sometimes', 'in:PROMOTE_ON_PROBATION,REPEAT_LEVEL'],
            'max_outstanding_units_before_repeat' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'max_extra_sessions' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'retake_policy' => ['sometimes', 'in:COUNT_ALL_ATTEMPTS,REPLACE_WITH_LATEST,KEEP_BEST'],
            'elective_failure_mode' => ['sometimes', 'in:RETAKE_SAME,ANY_ELECTIVE_SAME_UNITS'],
            'max_credit_units_per_semester' => ['sometimes', 'integer', 'min:1'],
            'min_credit_units_per_semester' => ['sometimes', 'integer', 'min:0'],
            'block_registration_on_prior_debt' => ['sometimes', 'boolean'],
            'require_published_results_before_next_semester' => ['sometimes', 'boolean'],
            'carryover_fee_type_id' => ['sometimes', 'nullable', 'integer', 'exists:fee_types,id'],
            // Two-phase progression + exam clearance (2026-11-24).
            'exam_clearance_enabled' => ['sometimes', 'boolean'],
            'exam_min_tuition_percent' => ['sometimes', 'integer', 'between:1,100'],
            'exam_lms_lock_enabled' => ['sometimes', 'boolean'],
        ]);

        $policy = PromotionPolicy::forMajorProgram($majorProgramId);

        // B24.6 — PUT /promotion-policies/2 previously accepted min 15 / max 10 outright; the
        // frontend already refuses this, but the server must too. Resolved against whichever of
        // the pair the request didn't touch, since either field alone is a valid partial update.
        $resolvedMax = $data['max_credit_units_per_semester'] ?? $policy->max_credit_units_per_semester;
        $resolvedMin = $data['min_credit_units_per_semester'] ?? $policy->min_credit_units_per_semester;
        if ($resolvedMin > $resolvedMax) {
            throw \App\Modules\Progression\Exceptions\ProgressionException::make(
                'INVALID_CREDIT_LOAD_RANGE',
                'min_credit_units_per_semester cannot exceed max_credit_units_per_semester.'
            );
        }

        $policy->update($data);

        return response()->json(['data' => $this->serialize($policy->fresh())]);
    }

    private function serialize(PromotionPolicy $p): array
    {
        return [
            'major_program_id' => $p->major_program_id,
            'probation_cgpa_below' => number_format((float) $p->probation_cgpa_below, 2, '.', ''),
            'withdraw_cgpa_below' => number_format((float) $p->withdraw_cgpa_below, 2, '.', ''),
            'probation_mode' => $p->probation_mode,
            'max_outstanding_units_before_repeat' => $p->max_outstanding_units_before_repeat,
            'max_extra_sessions' => $p->max_extra_sessions,
            'retake_policy' => $p->retake_policy,
            'elective_failure_mode' => $p->elective_failure_mode,
            'max_credit_units_per_semester' => $p->max_credit_units_per_semester,
            'min_credit_units_per_semester' => $p->min_credit_units_per_semester,
            'block_registration_on_prior_debt' => (bool) $p->block_registration_on_prior_debt,
            'require_published_results_before_next_semester' => (bool) $p->require_published_results_before_next_semester,
            'carryover_fee_type_id' => $p->carryover_fee_type_id,
            'exam_clearance_enabled' => (bool) ($p->exam_clearance_enabled ?? true),
            'exam_min_tuition_percent' => (int) ($p->exam_min_tuition_percent ?? 50),
            'exam_lms_lock_enabled' => (bool) ($p->exam_lms_lock_enabled ?? false),
            // 2026-11-24: ignored by readiness (every sheet must be published to finalize a semester); kept for compatibility.
            'deprecated_fields' => ['require_published_results_before_next_semester'],
        ];
    }
}
