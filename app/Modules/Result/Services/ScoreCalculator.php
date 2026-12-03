<?php

namespace App\Modules\Result\Services;

/**
 * Contract C4 — the ONE place score maths (and 2 dp rounding) lives. Pure:
 * no DB, no clock, so it is unit-testable and safe to call from preview.
 */
final class ScoreCalculator
{
    public function round2(float $value): float
    {
        return round($value, 2, PHP_ROUND_HALF_UP);
    }

    /**
     * Raw component score. Multiple items = sum of marks scaled to the weight.
     *
     * @param list<array{name: string, earned: float|int|string|null, max: float|int|string}> $items every mapped item of the component
     * @return array{score: float|null, missing: list<string>}
     *   score is null when there are no items, no weight, Σmax = 0, or the
     *   student has no graded item at all; `missing` lists un-graded items
     *   (all of them when nothing is graded).
     */
    public function rawComponent(array $items, int|float|null $weightPercent): array
    {
        $missing = [];
        $earnedSum = 0.0;
        $maxSum = 0.0;
        $graded = 0;

        foreach ($items as $item) {
            $maxSum += (float) $item['max'];
            if ($item['earned'] === null) {
                $missing[] = $item['name'];
                continue;
            }
            $graded++;
            $earnedSum += (float) $item['earned'];
        }

        if ($items === [] || $weightPercent === null || $maxSum <= 0.0 || $graded === 0) {
            return ['score' => null, 'missing' => $missing];
        }

        return ['score' => $this->round2($earnedSum / $maxSum * $weightPercent), 'missing' => $missing];
    }

    /**
     * Apply ONE adjustment step to a component value, clamped to [0, weight].
     *
     * @param 'ADD'|'SET' $mode
     * @return array{after: float|null, delta: float, capped: bool, applicable: bool}
     */
    public function applyStep(?float $current, string $mode, float $value, int|float $weight): array
    {
        if ($mode === 'SET') {
            $target = $value;
        } else {
            if ($current === null) {
                return ['after' => null, 'delta' => 0.0, 'capped' => false, 'applicable' => false];
            }
            $target = $current + $value;
        }

        $clamped = min(max($target, 0.0), (float) $weight);
        $after = $this->round2($clamped);
        $before = $current ?? 0.0;

        return [
            'after' => $after,
            'delta' => $this->round2($after - $before),
            'capped' => abs($clamped - $target) > 0.000001,
            'applicable' => true,
        ];
    }

    /**
     * Effective score: raw, then adjustments in chronological order (the
     * caller passes them oldest first), each clamped to [0, weight]; total =
     * ca + exam then the policy rounding.
     *
     * @param list<array{component: string, mode: 'ADD'|'SET', value: float|int|string}> $adjustments
     * @return array{ca: float|null, exam: float|null, total: float|null, steps: list<array{index: int, before: float|null, after: float|null, delta: float, capped: bool}>}
     */
    public function effective(?float $rawCa, ?float $rawExam, array $adjustments, int|float $caWeight, int|float $examWeight, string $rounding = 'NONE'): array
    {
        $state = ['CA' => $rawCa, 'EXAM' => $rawExam];
        $weights = ['CA' => $caWeight, 'EXAM' => $examWeight];
        $steps = [];

        // C4: SET fills first, then ADD deltas — stable within each group (chronological).
        $ordered = [];
        foreach (['SET', 'ADD'] as $mode) {
            foreach ($adjustments as $i => $adj) {
                if ($adj['mode'] === $mode) {
                    $ordered[$i] = $adj;
                }
            }
        }

        foreach ($ordered as $i => $adj) {
            $comp = $adj['component'];
            $r = $this->applyStep($state[$comp], $adj['mode'], (float) $adj['value'], $weights[$comp]);
            $steps[] = ['index' => $i, 'before' => $state[$comp], 'after' => $r['after'] ?? $state[$comp], 'delta' => $r['delta'], 'capped' => $r['capped']];
            if ($r['applicable']) {
                $state[$comp] = $r['after'];
            }
        }

        $ca = $state['CA'] !== null ? min(max($state['CA'], 0.0), (float) $caWeight) : null;
        $exam = $state['EXAM'] !== null ? min(max($state['EXAM'], 0.0), (float) $examWeight) : null;

        $total = ($ca === null && $exam === null) ? null : $this->round2((float) $ca + (float) $exam);
        if ($total !== null && $rounding === 'HALF_UP_INTEGER') {
            $total = (float) floor($total + 0.5);
        }

        return ['ca' => $ca, 'exam' => $exam, 'total' => $total, 'steps' => $steps];
    }
}
