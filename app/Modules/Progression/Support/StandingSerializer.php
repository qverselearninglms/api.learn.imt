<?php

namespace App\Modules\Progression\Support;

use App\Models\Progression\StudentSessionStanding;

/** A session standing as the API returns it: one shape for the standings screens and registration (2026-12-03). */
final class StandingSerializer
{
    /** @return array<string, mixed> */
    public static function toArray(StudentSessionStanding $s): array
    {
        return [
            'id' => $s->id,
            'student_id' => $s->student_id,
            'academic_session' => $s->academicSession !== null ? ['id' => $s->academicSession->id, 'name' => $s->academicSession->name] : null,
            'program' => $s->program !== null ? ['id' => $s->program->id, 'name' => $s->program->name, 'code' => $s->program->code] : null,
            'level' => $s->level !== null ? ['id' => $s->level->id, 'name' => $s->level->name, 'numeric_value' => $s->level->numeric_value] : null,
            'next_level' => $s->nextLevel !== null ? ['id' => $s->nextLevel->id, 'name' => $s->nextLevel->name, 'numeric_value' => $s->nextLevel->numeric_value] : null,
            'registration_status' => $s->registration_status,
            'system_outcome' => $s->system_outcome,
            'outcome' => $s->outcome,
            'is_overridden' => $s->override_reason !== null,
            'override_reason' => $s->override_reason,
            'decided_by' => $s->decidedBy !== null ? ['id' => $s->decidedBy->id, 'name' => trim(($s->decidedBy->first_name ?? '').' '.($s->decidedBy->last_name ?? ''))] : null,
            'decided_at' => optional($s->decided_at)?->toISOString(),
            'gpa' => $s->gpa !== null ? (string) $s->gpa : null,
            'cgpa' => $s->cgpa !== null ? (string) $s->cgpa : null,
            'credit_units_earned' => $s->credit_units_earned,
            'outstanding_carryover_units' => $s->outstanding_carryover_units,
            'financial_status' => $s->effectiveFinancialStatus(),
            'outstanding_amount' => $s->outstanding_amount !== null ? (string) $s->outstanding_amount : null,
            'debt_override' => $s->hasDebtOverride() ? [
                'by' => ['id' => $s->debt_override_by, 'name' => trim(($s->debtOverrideByUser?->first_name ?? '').' '.($s->debtOverrideByUser?->last_name ?? ''))],
                'at' => optional($s->debt_override_at)?->toISOString(),
                'reason' => $s->debt_override_reason,
            ] : null,
            'promotion_run_id' => $s->promotion_run_id,
            'state' => $s->state,
            // Two-phase progression (2026-11-24): created by "open the next session", not yet confirmed by a promotion run.
            'is_provisional' => (bool) $s->is_provisional,
        ];
    }
}
