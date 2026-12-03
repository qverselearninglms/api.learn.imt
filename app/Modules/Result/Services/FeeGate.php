<?php

namespace App\Modules\Result\Services;

use App\Models\Payment\Invoice;

/**
 * Contract C7 fee gate: a student is withheld when they hold an invoice for
 * the semester's academic session whose fee type is_mandatory and whose
 * status is PENDING, PARTIALLY_PAID or OVERDUE. Whether withholding is
 * ENFORCED at publish is the major program's result_policies.fee_gate_enabled;
 * this class only answers "who owes".
 */
class FeeGate
{
    public const OUTSTANDING_STATUSES = ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'];

    /**
     * @param iterable<int> $studentIds
     * @return array<int, true> student id => true for every student who owes
     */
    public function indebtedStudents(int $academicSessionId, iterable $studentIds): array
    {
        $ids = collect($studentIds)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Invoice::query()
            ->whereIn('student_id', $ids)
            ->where('session_id', $academicSessionId)
            ->whereIn('status', self::OUTSTANDING_STATUSES)
            ->whereHas('feeType', fn ($q) => $q->where('is_mandatory', true))
            ->distinct()
            ->pluck('student_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }
}
