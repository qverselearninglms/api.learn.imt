<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\Result\Grade;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultSheet;
use Illuminate\Support\Collection;

/**
 * Contract v1.1 (A46): the CA / exam percentage split for a row is the one the tutor set in
 * the Moodle gradebook (sheet.moodle_ca_weight / moodle_exam_weight, derived from the item
 * weights of the CA and EXAM items); the resolved scheme's ca/exam weights are only the
 * fallback. Neither available -> null (row flagged WEIGHTS_UNRESOLVED).
 */
class WeightResolver
{
    public function __construct(private readonly SchemeResolver $schemes)
    {
    }

    /**
     * Split derived from mapped items' Moodle weights. Needs a positive weight in BOTH components.
     *
     * @param Collection<int, \App\Models\MoodleSync\MoodleGradeItemMapping> $mappings
     * @return array{ca: float, exam: float}|null
     */
    public function fromMappings(Collection $mappings): ?array
    {
        $ca = (float) $mappings->where('component', 'CA')->sum(fn ($m) => (float) $m->moodle_weight);
        $exam = (float) $mappings->where('component', 'EXAM')->sum(fn ($m) => (float) $m->moodle_weight);
        if ($ca <= 0.0 || $exam <= 0.0) {
            return null;
        }

        $caPct = round($ca / ($ca + $exam) * 100, 2);

        return ['ca' => $caPct, 'exam' => round(100 - $caPct, 2)];
    }

    /** @return array{ca: float, exam: float, source: 'MOODLE'|'SCHEME'}|null */
    public function resolve(?ResultSheet $sheet, ?GradingScheme $scheme): ?array
    {
        if ($sheet !== null && $sheet->moodle_ca_weight !== null && $sheet->moodle_exam_weight !== null) {
            return ['ca' => (float) $sheet->moodle_ca_weight, 'exam' => (float) $sheet->moodle_exam_weight, 'source' => 'MOODLE'];
        }

        $w = $scheme !== null ? $this->schemes->weights($scheme) : null;

        return $w === null ? null : ['ca' => (float) $w['ca'], 'exam' => (float) $w['exam'], 'source' => 'SCHEME'];
    }

    public function forGrade(Grade $grade, ?GradingScheme $scheme): ?array
    {
        $offeringId = CourseOffering::query()->where('course_id', $grade->course_id)->where('semester_id', $grade->semester_id)->value('id');
        $sheet = $offeringId !== null ? ResultSheet::query()->where('course_offering_id', $offeringId)->first() : null;

        return $this->resolve($sheet, $scheme);
    }
}
