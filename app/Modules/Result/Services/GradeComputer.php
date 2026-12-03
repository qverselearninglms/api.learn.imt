<?php

namespace App\Modules\Result\Services;

use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustment;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use App\Modules\Result\Enums\RowFlag;

/**
 * Turns a grade's raw Moodle scores + its APPLIED adjustments into the
 * "effective" ca_score / exam_score / total_score, grade and grade point
 * (contract C4). Pure compute() for previews, persist() for real rows.
 */
class GradeComputer
{
    public function __construct(private readonly ScoreCalculator $calc, private readonly SchemeResolver $schemes, private readonly WeightResolver $weights)
    {
    }

    /**
     * @param list<array{component: string, mode: 'ADD'|'SET', value: float|string}> $adjustments oldest first
     * @return array{ca: float|null, exam: float|null, total: float|null, scale: \App\Models\Result\GradeScale|null, steps: list<array<string, mixed>>}|null null when the weights are unknown
     */
    public function compute(?float $rawCa, ?float $rawExam, array $adjustments, GradingScheme $scheme, ResultPolicy $policy, ?array $weights = null): ?array
    {
        if ($weights === null) {
            return null;
        }

        $eff = $this->calc->effective($rawCa, $rawExam, $adjustments, (float) $weights['ca'], (float) $weights['exam'], $policy->total_rounding ?? 'NONE');
        $eff['scale'] = $this->schemes->lookup($scheme, $eff['total']);

        return $eff;
    }

    /** Recompute one grade from raw + APPLIED adjustments and save it (no status change). */
    public function persist(Grade $grade, ?array $weights = null): Grade
    {
        $grade->loadMissing('student.program');
        $program = $grade->student?->program;
        ['scheme' => $scheme] = $this->schemes->resolveForProgram($program);
        $policy = ResultPolicy::forMajorProgram($program?->major_program_id);

        $flags = collect($grade->flags ?? [])->reject(fn ($f) => in_array($f, [RowFlag::SCHEME_UNRESOLVED->value, RowFlag::WEIGHTS_UNRESOLVED->value], true));
        $weights ??= $this->weights->forGrade($grade, $scheme);

        $adjustments = GradeAdjustment::query()->where('grade_id', $grade->id)->where('status', 'APPLIED')->orderBy('id')->get();
        $fold = $adjustments->map(fn (GradeAdjustment $a) => ['component' => $a->component, 'mode' => $a->mode(), 'value' => (float) $a->value])->all();

        $result = $scheme !== null && $weights !== null ? $this->compute($grade->raw_ca_score !== null ? (float) $grade->raw_ca_score : null, $grade->raw_exam_score !== null ? (float) $grade->raw_exam_score : null, $fold, $scheme, $policy, $weights) : null;

        if ($result === null) {
            $flags->push(($scheme === null ? RowFlag::SCHEME_UNRESOLVED : RowFlag::WEIGHTS_UNRESOLVED)->value);
            $grade->fill([
                'grading_scheme_id' => null, 'ca_score' => null, 'exam_score' => null, 'total_score' => null,
                'grade_scale_id' => null, 'grade_point' => null, 'adjustment_total' => 0,
            ]);
        } else {
            // Keep each APPLIED adjustment's recorded delta honest after a re-pull / revert.
            foreach ($result['steps'] as $step) {
                $adj = $adjustments[$step['index']] ?? null;
                if ($adj !== null) {
                    $adj->update(['before_value' => $step['before'], 'after_value' => $step['after'], 'applied_delta' => $step['delta'], 'capped' => $step['capped']]);
                }
            }

            $grade->fill([
                'grading_scheme_id' => $scheme->id,
                'ca_score' => $result['ca'],
                'exam_score' => $result['exam'],
                'total_score' => $result['total'],
                'adjustment_total' => $this->calc->round2(collect($result['steps'])->sum('delta')),
                'grade_scale_id' => $result['scale']?->id,
                'grade_point' => $result['scale']?->grade_point,
            ]);
        }

        $grade->flags = $flags->unique()->values()->all() ?: null;
        $grade->save();

        return $grade;
    }
}
