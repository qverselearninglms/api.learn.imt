<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\Semester;
use App\Models\Result\Grade;
use App\Models\User\Student;
use Illuminate\Support\Collection;

/**
 * Session promotion (A47) §9 — retake-aware GPA/CGPA. `grades` is unique
 * per (student, course, semester); a retake is a new row in a later
 * semester, so a course can appear more than once in a student's history.
 */
class RetakeAwareGpaCalculator
{
    /** GPA for the two semesters of one session (credit-unit-weighted average grade point, all attempts in that session count as taken). */
    public function sessionGpa(Student $student, array $semesterIds): ?float
    {
        $rows = Grade::query()
            ->where('student_id', $student->id)
            ->whereIn('semester_id', $semesterIds)
            ->where('status', 'PUBLISHED')
            ->with('course')
            ->get();

        return $this->weightedAverage($rows);
    }

    /** Cumulative GPA across the student's whole history, respecting retake_policy. */
    public function cgpa(Student $student, string $retakePolicy): ?float
    {
        $all = Grade::query()
            ->where('student_id', $student->id)
            ->where('status', 'PUBLISHED')
            ->with(['course', 'semester.academicSession'])
            ->get()
            ->sortBy(fn (Grade $g) => [
                $g->semester?->academicSession?->start_date?->timestamp ?? 0,
                $g->semester?->start_date?->timestamp ?? 0,
                $g->id,
            ]);

        $rows = $this->applyRetakePolicy($all, $retakePolicy);

        return $this->weightedAverage($rows);
    }

    public function creditUnitsEarned(Student $student, string $retakePolicy): int
    {
        $all = Grade::query()
            ->where('student_id', $student->id)
            ->where('status', 'PUBLISHED')
            ->where('grade_point', '>', 0)
            ->with('course')
            ->get();

        $rows = $this->applyRetakePolicy($all, $retakePolicy);

        return (int) $rows->sum(fn (Grade $g) => $g->course?->credit_units ?? 0);
    }

    /** @param Collection<int, Grade> $rows chronological order (oldest first) */
    private function applyRetakePolicy(Collection $rows, string $retakePolicy): Collection
    {
        return match ($retakePolicy) {
            'REPLACE_WITH_LATEST' => $rows->groupBy('course_id')->map(fn (Collection $g) => $g->last())->values(),
            'KEEP_BEST' => $rows->groupBy('course_id')->map(fn (Collection $g) => $g->sortByDesc('grade_point')->first())->values(),
            default => $rows, // COUNT_ALL_ATTEMPTS
        };
    }

    /** @param Collection<int, Grade> $rows */
    private function weightedAverage(Collection $rows): ?float
    {
        $totalUnits = 0;
        $totalPoints = 0.0;

        foreach ($rows as $grade) {
            $units = $grade->course?->credit_units ?? 0;
            if ($units <= 0 || $grade->grade_point === null) {
                continue;
            }
            $totalUnits += $units;
            $totalPoints += $units * (float) $grade->grade_point;
        }

        return $totalUnits > 0 ? round($totalPoints / $totalUnits, 2) : null;
    }
}
