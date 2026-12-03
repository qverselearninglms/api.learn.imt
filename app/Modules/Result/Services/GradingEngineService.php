<?php

namespace App\Modules\Result\Services;

use App\Models\Academic\Semester;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\GradeScale;
use App\Models\Result\TermResultSummary;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Multi-Structure Portal restructure, README.md §5 / api-v2.md §9.4.
 * Branches score computation and post-publish aggregate recompute by a
 * student's Program's GradingScheme, instead of the single hardcoded
 * "one global grade_scales table + CgpaHistory" path every grade used to
 * go through. A null scheme (the vast majority of existing students)
 * behaves exactly as before — this is additive, not a rewrite of the
 * existing CREDIT_WEIGHTED_GPA path, which stays in
 * ResultService::calculateCgpa()'s original formula (delegated to here
 * so publish-time auto-recompute and the existing manual
 * POST /cgpa/calculate/{studentId}/{semesterId} endpoint share one
 * implementation).
 */
class GradingEngineService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function schemeTypeForStudent(Student $student): string
    {
        $student->loadMissing('program.gradingScheme');

        return $student->program?->gradingScheme?->scheme_type ?? 'CREDIT_WEIGHTED_GPA';
    }

    /**
     * Scheme-aware replacement for ResultService's old computeScore() —
     * scopes the GradeScale lookup to the student's Program's
     * grading_scheme_id (null = the institution's default GPA scale,
     * exactly today's behavior for every existing student).
     *
     * @return array{totalScore: float|null, gradeScaleId: int|null, gradePoint: float|null}
     */
    public function computeScore(Student $student, ?float $caScore, ?float $examScore): array
    {
        if ($caScore === null && $examScore === null) {
            return ['totalScore' => null, 'gradeScaleId' => null, 'gradePoint' => null];
        }

        $totalScore = (float) $caScore + (float) $examScore;
        $student->loadMissing('program.gradingScheme');
        $schemeId = $student->program?->grading_scheme_id;

        // The seeded "University 5-Point GPA" row exists only for
        // GET /grading-schemes listing symmetry (see the seed migration's
        // docblock) — the real scale rows it represents are the historical
        // ones with grading_scheme_id = NULL, never re-pointed at this
        // row's id. If a Program is ever explicitly assigned this row
        // (instead of leaving grading_scheme_id null, which means the same
        // thing), normalize back to null here so the lookup still finds
        // the real rows instead of matching nothing.
        if ($schemeId !== null && $student->program?->gradingScheme?->name === 'University 5-Point GPA') {
            $schemeId = null;
        }

        $scale = GradeScale::query()
            ->where('grading_scheme_id', $schemeId)
            ->where('min_score', '<=', $totalScore)
            ->where('max_score', '>=', $totalScore)
            ->first();

        return [
            'totalScore' => $totalScore,
            'gradeScaleId' => $scale?->id,
            'gradePoint' => $scale?->grade_point !== null ? (float) $scale->grade_point : null,
        ];
    }

    /**
     * Called after PublishService::publish() publishes a batch
     * of grades — recomputes whichever aggregate applies per affected
     * student's scheme. CREDIT_WEIGHTED_GPA reuses the existing
     * CgpaHistory formula; SIMPLE_AVERAGE writes term_result_summaries
     * (average score + class position, ranked within the same
     * Program+Level cohort — the "class" definition confirmed for this
     * build); PASS_FAIL needs no aggregate table beyond Grade.status.
     *
     * @param Collection<int, int> $studentIds
     * @return array{cgpaHistoryRows: int, termResultSummaryRows: int}
     */
    public function recomputeAggregates(int $semesterId, Collection $studentIds, User $actor): array
    {
        $cgpaRows = 0;
        $termRows = 0;

        foreach ($studentIds->unique()->values() as $studentId) {
            $student = Student::query()->with('program.gradingScheme')->find($studentId);
            if ($student === null) {
                continue;
            }

            match ($student->program?->gradingScheme?->scheme_type ?? 'CREDIT_WEIGHTED_GPA') {
                'SIMPLE_AVERAGE' => $this->recomputeTermResult($student, $semesterId) && $termRows++,
                'PASS_FAIL' => null,
                default => $this->recomputeCgpa($studentId, $semesterId, $actor) && $cgpaRows++,
            };
        }

        return ['cgpaHistoryRows' => $cgpaRows, 'termResultSummaryRows' => $termRows];
    }

    /**
     * result_README.md "CGPA calculation: weighted average of grade points
     * x credit units across all semesters." Moved here (unchanged formula)
     * from ResultService so both the manual calculate endpoint and
     * publish-time auto-recompute share one implementation.
     */
    public function recomputeCgpa(int $studentId, int $semesterId, User $actor): CgpaHistory
    {
        return DB::transaction(function () use ($studentId, $semesterId, $actor) {
            $semesterGrades = Grade::query()->with('course')->where('student_id', $studentId)->where('semester_id', $semesterId)->where('status', 'PUBLISHED')->get();

            $semesterUnits = $semesterGrades->sum(fn (Grade $g) => $g->course->credit_units);
            $semesterPoints = $semesterGrades->sum(fn (Grade $g) => (float) $g->grade_point * $g->course->credit_units);
            $gpa = $semesterUnits > 0 ? round($semesterPoints / $semesterUnits, 2) : 0.0;

            $allGrades = Grade::query()->with('course')->where('student_id', $studentId)->where('status', 'PUBLISHED')->get();
            $totalUnits = $allGrades->sum(fn (Grade $g) => $g->course->credit_units);
            $totalPoints = $allGrades->sum(fn (Grade $g) => (float) $g->grade_point * $g->course->credit_units);
            $cgpa = $totalUnits > 0 ? round($totalPoints / $totalUnits, 2) : 0.0;

            $old = CgpaHistory::query()->where('student_id', $studentId)->where('semester_id', $semesterId)->first()?->only(['gpa', 'cgpa']);

            $history = CgpaHistory::query()->updateOrCreate(
                ['student_id' => $studentId, 'semester_id' => $semesterId],
                ['gpa' => $gpa, 'cgpa' => $cgpa, 'total_credit_units' => $semesterUnits, 'created_at' => now()]
            );

            Student::query()->where('id', $studentId)->update(['current_cgpa' => $cgpa]);

            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'CgpaHistory', 'entityId' => $history->id, 'oldValues' => $old, 'newValues' => ['gpa' => $gpa, 'cgpa' => $cgpa]]);
            Log::info('CGPA recomputed', ['studentId' => $studentId, 'semesterId' => $semesterId, 'gpa' => $gpa, 'cgpa' => $cgpa]);

            return $history;
        });
    }

    /**
     * WAEC-style: unweighted mean of this semester's PUBLISHED subject
     * scores, plus class position among the student's Program+Level
     * cohort. cumulative_average is a running mean of this student's own
     * average_score across every term_result_summaries row to date
     * (including the one just written) — the field's plain reading, no
     * chronological semester-ordering assumption beyond "every term
     * published so far".
     */
    private function recomputeTermResult(Student $student, int $semesterId): bool
    {
        $grades = Grade::query()->where('student_id', $student->id)->where('semester_id', $semesterId)->where('status', 'PUBLISHED')->get();
        if ($grades->isEmpty()) {
            return false;
        }

        $averageScore = round((float) $grades->avg('total_score'), 2);

        TermResultSummary::query()->updateOrCreate(
            ['student_id' => $student->id, 'semester_id' => $semesterId],
            ['average_score' => $averageScore, 'subject_count' => $grades->count(), 'created_at' => now()]
        );

        $cumulativeAverage = round((float) TermResultSummary::query()->where('student_id', $student->id)->avg('average_score'), 2);
        TermResultSummary::query()->where('student_id', $student->id)->where('semester_id', $semesterId)->update(['cumulative_average' => $cumulativeAverage]);

        $this->recomputeClassPositions($student->program_id, $student->current_level_id, $semesterId);

        return true;
    }

    /** Competition ranking (ties share a position; the next distinct score skips ahead) within the same Program+Level cohort for this semester. */
    private function recomputeClassPositions(?int $programId, ?int $levelId, int $semesterId): void
    {
        if ($programId === null || $levelId === null) {
            return;
        }

        $cohort = TermResultSummary::query()
            ->where('semester_id', $semesterId)
            ->whereHas('student', fn ($q) => $q->where('program_id', $programId)->where('current_level_id', $levelId))
            ->orderByDesc('average_score')
            ->get();

        $total = $cohort->count();
        $position = 0;
        $lastScore = null;

        foreach ($cohort as $index => $row) {
            if ($lastScore === null || (float) $row->average_score !== $lastScore) {
                $position = $index + 1;
                $lastScore = (float) $row->average_score;
            }
            $row->update(['position_in_class' => $position, 'total_students_in_class' => $total]);
        }
    }
}
