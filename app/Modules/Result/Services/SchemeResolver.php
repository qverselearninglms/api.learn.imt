<?php

namespace App\Modules\Result\Services;

use App\Models\Academic\Program;
use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use Illuminate\Support\Collection;

/**
 * Contract C4 scheme resolution: program override ?? major-program default
 * ?? unresolved. Also owns "which grade_scales belong to a scheme" so the
 * lookup is never the global list.
 */
class SchemeResolver
{
    /** The seeded scheme whose real scales are the historical grading_scheme_id = NULL rows (see GradingEngineService). */
    public const LEGACY_SCHEME_NAME = 'University 5-Point GPA';

    /** @var array<int, Collection<int, GradeScale>> */
    private array $scaleCache = [];

    /** @return array{scheme: GradingScheme|null, source: 'PROGRAM'|'MAJOR_PROGRAM'|'UNRESOLVED'} */
    public function resolveForProgram(?Program $program): array
    {
        if ($program === null) {
            return ['scheme' => null, 'source' => 'UNRESOLVED'];
        }

        if ($program->grading_scheme_id !== null) {
            $scheme = GradingScheme::query()->find($program->grading_scheme_id);
            if ($scheme !== null) {
                return ['scheme' => $scheme, 'source' => 'PROGRAM'];
            }
        }

        if ($program->major_program_id !== null) {
            $defaultId = ResultPolicy::query()->where('major_program_id', $program->major_program_id)->value('default_grading_scheme_id');
            $scheme = $defaultId !== null ? GradingScheme::query()->find($defaultId) : null;
            if ($scheme !== null) {
                return ['scheme' => $scheme, 'source' => 'MAJOR_PROGRAM'];
            }
        }

        return ['scheme' => null, 'source' => 'UNRESOLVED'];
    }

    /** @return Collection<int, GradeScale> ordered by min_score ascending */
    public function scalesFor(GradingScheme $scheme): Collection
    {
        return $this->scaleCache[$scheme->id] ??= GradeScale::query()
            ->where('grading_scheme_id', $this->scaleOwnerId($scheme))
            ->orderBy('min_score')
            ->get();
    }

    /** grade_scales.grading_scheme_id value that holds this scheme's rows (NULL for the seeded legacy scheme). */
    public function scaleOwnerId(GradingScheme $scheme): ?int
    {
        return $scheme->name === self::LEGACY_SCHEME_NAME ? null : $scheme->id;
    }

    public function forgetScales(?int $schemeId = null): void
    {
        $schemeId === null ? $this->scaleCache = [] : $this->scaleCache = array_diff_key($this->scaleCache, [$schemeId => true]);
    }

    public function lookup(GradingScheme $scheme, ?float $total): ?GradeScale
    {
        if ($total === null) {
            return null;
        }

        return $this->scalesFor($scheme)->first(fn (GradeScale $s) => $total >= (float) $s->min_score && $total <= (float) $s->max_score);
    }

    /** Weights present (so a component can be computed at all). */
    public function weights(GradingScheme $scheme): ?array
    {
        if ($scheme->ca_weight_percent === null || $scheme->exam_weight_percent === null) {
            return null;
        }

        return ['ca' => (int) $scheme->ca_weight_percent, 'exam' => (int) $scheme->exam_weight_percent];
    }

    public function isPass(GradingScheme $scheme, ?GradeScale $scale, ?float $total): bool
    {
        if ($total === null) {
            return false;
        }
        if ($scheme->scheme_type === 'PASS_FAIL' || $scale === null || $scale->grade_point === null) {
            return $total >= (float) ($scheme->pass_mark ?? 40);
        }

        return (float) $scale->grade_point > 0;
    }

    /**
     * Contract C4 validity. Contiguous means each scale starts exactly 0.01
     * above the previous max (the existing seeded scales are 39.99 -> 40.00).
     *
     * @return list<string> human-readable problems; empty = valid
     */
    public function validate(GradingScheme $scheme): array
    {
        $errors = [];

        if ($scheme->scheme_type === 'PASS_FAIL') {
            return $scheme->pass_mark === null ? ['PASS_FAIL scheme requires passMark.'] : [];
        }

        // v1.1 (A46): weights are only a FALLBACK for offerings whose Moodle gradebook sets none,
        // so both may be empty; if either is set they must total 100.
        $hasCa = $scheme->ca_weight_percent !== null;
        $hasExam = $scheme->exam_weight_percent !== null;
        if (($hasCa || $hasExam) && (! $hasCa || ! $hasExam || (int) $scheme->ca_weight_percent + (int) $scheme->exam_weight_percent !== 100)) {
            $errors[] = 'caWeightPercent + examWeightPercent must equal 100 when set (they are only a fallback for offerings whose Moodle gradebook sets no weights).';
        }

        $scales = $this->scalesFor($scheme)->values();
        if ($scales->isEmpty()) {
            return array_merge($errors, ['Grade scales must cover 0-100.']);
        }

        if (abs((float) $scales->first()->min_score) > 0.000001) {
            $errors[] = 'Grade scales must start at 0.';
        }
        if (abs((float) $scales->last()->max_score - 100.0) > 0.000001) {
            $errors[] = 'Grade scales must end at 100.';
        }
        for ($i = 1; $i < $scales->count(); $i++) {
            $gap = round((float) $scales[$i]->min_score - (float) $scales[$i - 1]->max_score, 2);
            if ($gap < 0.0 || ($gap > 0.0 && abs($gap - 0.01) > 0.000001) || $gap === 0.0) {
                $errors[] = "Grade scales must be contiguous with no overlap (problem between {$scales[$i - 1]->grade} and {$scales[$i]->grade}).";
            }
        }

        return $errors;
    }
}
