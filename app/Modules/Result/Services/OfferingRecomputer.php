<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleGradeItemMapping;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustment;
use App\Models\Result\ResultSheet;
use App\Models\User\Student;
use App\Modules\Result\Enums\RowFlag;
use Illuminate\Support\Facades\DB;

/**
 * Builds every ENROLLED student's raw CA/exam scores for one offering from the
 * already-stored Moodle data (moodle_sync_grades + moodle_grade_item_mappings)
 * and recomputes effective scores. Used by the Moodle pull AND by the item
 * mapping PATCH, so both paths share one implementation (C4 re-pull rules).
 */
class OfferingRecomputer
{
    public function __construct(
        private readonly ScoreCalculator $calc,
        private readonly SchemeResolver $schemes,
        private readonly GradeComputer $computer,
        private readonly WeightResolver $weightResolver,
    ) {
    }

    /**
     * @return array{created: int, updated: int, skipped: int, drift: int}
     */
    public function run(CourseOffering $offering, bool $fromPull = false): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'drift' => 0];

        return DB::transaction(function () use ($offering, $fromPull, $stats) {
            $sheet = ResultSheet::query()->where('course_offering_id', $offering->id)->lockForUpdate()->first() ?? ResultSheet::forOffering($offering->id);
            $sync = $offering->moodleSyncCourse;

            $mappings = $sync !== null ? MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->get() : collect();
            $sheet->unmapped_item_count = $mappings->where('component', 'UNMAPPED')->count();
            $moodleSplit = $this->weightResolver->fromMappings($mappings);
            $sheet->moodle_ca_weight = $moodleSplit['ca'] ?? null;
            $sheet->moodle_exam_weight = $moodleSplit['exam'] ?? null;
            if ($fromPull) {
                $sheet->last_pulled_at = now();
            }
            $sheet->save();

            $itemsByComponent = [
                'CA' => $mappings->where('component', 'CA')->values(),
                'EXAM' => $mappings->where('component', 'EXAM')->values(),
            ];

            $earned = [];
            if ($sync !== null) {
                $userToStudent = Student::query()->pluck('id', 'user_id');
                MoodleSyncGrade::query()->with('syncUser')->where('moodle_sync_course_id', $sync->id)->get()->each(function (MoodleSyncGrade $g) use (&$earned, $userToStudent) {
                    $studentId = $userToStudent[$g->syncUser?->user_id] ?? null;
                    if ($studentId !== null && $g->grade !== null) {
                        $earned[$studentId][$g->moodle_grade_item_id] = (float) $g->grade;
                    }
                });
            }

            $roster = StudentEnrollment::query()->where('offering_id', $offering->id)->where('status', 'ENROLLED')->pluck('student_id')->unique();
            $students = Student::query()->with('program')->whereIn('id', $roster)->get();

            foreach ($students as $student) {
                $grade = Grade::query()->where('student_id', $student->id)->where('course_id', $offering->course_id)->where('semester_id', $offering->semester_id)->lockForUpdate()->first();

                if ($grade !== null && $grade->source === 'MANUAL') {
                    $stats['skipped']++;
                    continue;
                }
                if ($grade === null && $sheet->status !== 'DRAFT') {
                    $stats['skipped']++;
                    continue;
                }

                ['scheme' => $scheme] = $this->schemes->resolveForProgram($student->program);
                $weights = $this->weightResolver->resolve($sheet, $scheme);

                $raw = [];
                $missingFlags = [];
                foreach (['CA' => 'ca', 'EXAM' => 'exam'] as $comp => $key) {
                    $items = $itemsByComponent[$comp]->map(fn (MoodleGradeItemMapping $m) => [
                        'name' => $m->item_name,
                        'earned' => $earned[$student->id][$m->moodle_grade_item_id] ?? null,
                        'max' => (float) $m->grade_max,
                    ])->all();
                    $res = $this->calc->rawComponent($items, $weights[$key] ?? null);
                    $raw[$comp] = $res['score'];
                    if ($items !== [] && $res['missing'] !== []) {
                        $missingFlags[] = ($comp === 'CA' ? RowFlag::MISSING_CA : RowFlag::MISSING_EXAM)->value;
                    }
                }

                if ($grade === null) {
                    $grade = Grade::query()->create([
                        'student_id' => $student->id, 'course_id' => $offering->course_id, 'semester_id' => $offering->semester_id,
                        'source' => 'MOODLE', 'status' => 'DRAFT', 'raw_ca_score' => $raw['CA'], 'raw_exam_score' => $raw['EXAM'],
                        'flags' => $missingFlags ?: null, 'moodle_pulled_at' => now(),
                    ]);
                    $this->computer->persist($grade, $weights);
                    $stats['created']++;
                    continue;
                }

                if ($grade->status !== 'DRAFT') {
                    // C4: past DRAFT the raw scores are frozen; surface the difference instead.
                    $differs = $this->differs($grade->raw_ca_score, $raw['CA']) || $this->differs($grade->raw_exam_score, $raw['EXAM']);
                    $flags = collect($grade->flags ?? [])->reject(fn ($f) => $f === RowFlag::MOODLE_DRIFT->value);
                    if ($differs) {
                        $flags->push(RowFlag::MOODLE_DRIFT->value);
                        $grade->moodle_drift = ['rawCa' => $raw['CA'], 'rawExam' => $raw['EXAM'], 'detectedAt' => now()->toISOString()];
                        $stats['drift']++;
                    } else {
                        $grade->moodle_drift = null;
                    }
                    $grade->flags = $flags->unique()->values()->all() ?: null;
                    if ($fromPull) {
                        $grade->moodle_pulled_at = now();
                    }
                    $grade->save();
                    continue;
                }

                // DRAFT: raw updated, adjustments re-applied; SET adjustments made redundant by a real Moodle grade are SUPERSEDED.
                $flags = collect($grade->flags ?? [])->reject(fn ($f) => in_array($f, [RowFlag::MISSING_CA->value, RowFlag::MISSING_EXAM->value, RowFlag::MOODLE_DRIFT->value], true));
                foreach ($missingFlags as $f) {
                    $flags->push($f);
                }

                foreach (['CA' => 'raw_ca_score', 'EXAM' => 'raw_exam_score'] as $comp => $col) {
                    if ($raw[$comp] !== null) {
                        $superseded = GradeAdjustment::query()->where('grade_id', $grade->id)->where('component', $comp)
                            ->whereIn('type', ['SET_MISSING', 'SET'])->whereIn('status', ['APPLIED', 'PENDING_APPROVAL'])->update(['status' => 'SUPERSEDED']);
                        if ($superseded > 0) {
                            $flags->push(RowFlag::ADJUSTMENT_SUPERSEDED->value);
                        }
                    }
                }

                $grade->fill(['raw_ca_score' => $raw['CA'], 'raw_exam_score' => $raw['EXAM'], 'moodle_drift' => null]);
                $grade->flags = $flags->unique()->values()->all() ?: null;
                if ($fromPull) {
                    $grade->moodle_pulled_at = now();
                }
                $grade->save();
                $this->computer->persist($grade, $weights);
                $stats['updated']++;
            }

            return $stats;
        });
    }

    private function differs(mixed $a, ?float $b): bool
    {
        if ($a === null || $b === null) {
            return $a !== $b;
        }

        return abs((float) $a - $b) > 0.004;
    }
}
