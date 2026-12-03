<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\Semester;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\PromotionPolicy;
use App\Models\Result\Grade;
use App\Models\User\Student;
use Illuminate\Support\Collection;

/**
 * Session promotion (A47) §8 — carryovers are derived from grades, never
 * stored as a maintained list. "Pass" reuses the codebase's existing
 * definition (CourseService::hasPassedPrerequisites): a PUBLISHED grade
 * with grade_point > 0.
 */
class CarryoverService
{
    /**
     * @param list<int> $missingGradeCourseIds B26 — course ids this student is missing an
     *     approved-or-better grade for, THIS run only (missing_grades: "CARRYOVER"). Overrides
     *     whatever reason (or none) the normal derivation below would have produced.
     * @return Collection<int, array{
     *     course: Course, offeringId: ?int, reason: string,
     *     lastAttemptSession: ?string, locked: bool, offeringMissing: bool,
     * }>
     */
    public function outstandingCourses(Student $student, PromotionPolicy $policy, ?Semester $targetSemester = null, array $missingGradeCourseIds = []): Collection
    {
        $currentLevelValue = $student->currentLevel?->numeric_value;
        if ($currentLevelValue === null) {
            return collect();
        }

        // Direct entry (2026-11-28): courses below the level the student
        // started at are exempt, except those of a course group required for
        // direct entry (General Studies), which they must still take.
        $entryLevelValue = $student->entry_level_id !== null
            ? (int) (\App\Models\Academic\Level::query()->whereKey($student->entry_level_id)->value('numeric_value') ?? 0)
            : 0;
        $programCourses = ProgramCourse::query()
            ->where('program_id', $student->program_id)
            ->with('course.level', 'course.courseGroup')
            ->get()
            ->filter(fn (ProgramCourse $pc) => ($pc->course?->level?->numeric_value ?? PHP_INT_MAX) <= $currentLevelValue)
            ->filter(fn (ProgramCourse $pc) => ($pc->course?->level?->numeric_value ?? PHP_INT_MAX) >= $entryLevelValue
                || (bool) $pc->course?->courseGroup?->required_for_direct_entry)
            // A course group required only from a session on (2026-11-29):
            // students admitted before it are exempt.
            ->filter(function (ProgramCourse $pc) use ($student) {
                $from = $pc->course?->courseGroup?->required_from_session_id;
                if ($from === null) {
                    return true;
                }
                $entryStart = $student->entry_session_id !== null ? \App\Models\Academic\AcademicSession::query()->whereKey($student->entry_session_id)->value('start_date') : null;
                $fromStart = \App\Models\Academic\AcademicSession::query()->whereKey($from)->value('start_date');

                return $entryStart === null || $fromStart === null || $entryStart >= $fromStart;
            });

        $courseIds = $programCourses->pluck('course_id')->all();

        // B19.5/B21 — courses the student is already ENROLLED in for the target semester are
        // never carryovers (that's this semester's own registration, not an outstanding debt).
        $currentlyRegisteredCourseIds = $targetSemester !== null
            ? StudentEnrollment::query()
                ->where('student_id', $student->id)
                ->where('semester_id', $targetSemester->id)
                ->where('status', 'ENROLLED')
                ->whereHas('offering')
                ->with('offering')
                ->get()
                ->map(fn (StudentEnrollment $e) => $e->offering?->course_id)
                ->filter()
                ->all()
            : [];

        // Every PUBLISHED attempt for these courses, newest attempt last per course (ordered by session/semester start, then id).
        $attempts = Grade::query()
            ->whereIn('course_id', $courseIds)
            ->where('student_id', $student->id)
            ->where('status', 'PUBLISHED')
            ->with(['semester.academicSession'])
            ->get()
            ->sortBy(fn (Grade $g) => [
                $g->semester?->academicSession?->start_date?->timestamp ?? 0,
                $g->semester?->start_date?->timestamp ?? 0,
                $g->id,
            ])
            ->groupBy('course_id');

        // Courses taken in an earlier term and still waiting for a result
        // (2026-12-03): registered, no published grade yet. Not "not taken";
        // they become carryovers only if the published result is a fail.
        $beforeStart = $targetSemester?->start_date;
        $awaitingResultCourseIds = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('status', ['ENROLLED', 'COMPLETED'])
            ->when($targetSemester !== null, fn ($q) => $q->where('semester_id', '!=', $targetSemester->id))
            ->when($beforeStart !== null, fn ($q) => $q->whereIn('semester_id', \Illuminate\Support\Facades\DB::table('semesters')->where('start_date', '<', $beforeStart)->select('id')))
            ->with('offering')
            ->get()
            ->map(fn (StudentEnrollment $e) => $e->offering?->course_id)
            ->filter()
            ->unique()
            ->all();

        // Which semester of its session the target is (1 = first, 2 = second),
        // the way curriculum offerings are placed (2026-12-03). A carryover
        // whose course runs in the other semester is taken then, not now.
        $targetTerm = null;
        if ($targetSemester !== null) {
            $position = Semester::query()->where('academic_session_id', $targetSemester->academic_session_id)
                ->orderBy('start_date')->orderBy('id')->pluck('id')->search($targetSemester->id);
            $targetTerm = $position === false ? null : $position + 1;
        }

        $outstanding = collect();
        $passedElectiveUnitsAtLevel = $this->passedElectiveUnitsAtLevel($programCourses, $attempts);

        foreach ($programCourses as $pc) {
            $course = $pc->course;
            if ($course === null || in_array($course->id, $currentlyRegisteredCourseIds, true)) {
                continue;
            }

            $courseAttempts = $attempts->get($course->id, collect());
            $latest = $courseAttempts->last();

            $reason = null;
            $lastAttemptSession = null;
            $courseLevelValue = $course->level?->numeric_value;

            // B19.5/B21 — NOT_TAKEN must come from a strictly LOWER level than the student's
            // current one. A required course AT the current level with no grade yet isn't an
            // outstanding carryover — it's simply this semester's own coursework
            // (level_courses), not yet attempted because the semester hasn't happened. A FAILED
            // retake, below, is allowed to be at the current level (a genuine repeat).
            if ($latest === null) {
                if ($pc->is_required && $courseLevelValue !== null && $courseLevelValue < $currentLevelValue
                    && ! in_array($course->id, $awaitingResultCourseIds, true)) {
                    $reason = 'NOT_TAKEN';
                }
            } elseif ((float) $latest->grade_point <= 0.0) {
                $reason = 'FAILED';
                $lastAttemptSession = $latest->semester?->academicSession?->name;

                if (
                    $course->course_type === 'ELECTIVE'
                    && $policy->elective_failure_mode === 'ANY_ELECTIVE_SAME_UNITS'
                    && ($passedElectiveUnitsAtLevel[$course->level_id] ?? 0) >= $course->credit_units
                ) {
                    $reason = null; // cleared by an equal/greater-unit elective pass at the same level.
                }
            }

            // B26 — a course this run is explicitly carrying forward because it has no grade
            // (missing_grades: "CARRYOVER") always becomes a MISSING_GRADE carryover, whatever
            // the normal derivation above decided (including "no carryover at all" for a
            // current-level, not-yet-due course — this run has decided it IS due now).
            if (in_array($course->id, $missingGradeCourseIds, true)) {
                $reason = 'MISSING_GRADE';
            }

            if ($reason === null) {
                continue;
            }

            $offering = null;
            $offeringMissing = false;
            if ($targetSemester !== null) {
                $offering = CourseOffering::query()
                    ->where('course_id', $course->id)
                    ->where('semester_id', $targetSemester->id)
                    ->first();
                $offeringMissing = $offering === null;
                if ($offeringMissing && $targetTerm !== null && $course->curriculum_semester !== null
                    && (int) $course->curriculum_semester !== $targetTerm) {
                    continue;   // a course of the other semester: it is a carryover then
                }
            }

            $outstanding->push([
                'course' => $course,
                'offeringId' => $offering?->id,
                'reason' => $reason,
                'lastAttemptSession' => $lastAttemptSession,
                'locked' => true,
                'offeringMissing' => $offeringMissing,
            ]);
        }

        return $outstanding->values();
    }

    /** @param list<int> $missingGradeCourseIds B26 */
    public function outstandingUnitsTotal(Student $student, PromotionPolicy $policy, array $missingGradeCourseIds = []): int
    {
        return $this->outstandingCourses($student, $policy, null, $missingGradeCourseIds)->sum(fn (array $row) => $row['course']->credit_units);
    }

    /** @return array<int, int> level_id => total credit units passed among electives at that level */
    private function passedElectiveUnitsAtLevel(Collection $programCourses, Collection $attemptsByCourse): array
    {
        $totals = [];

        foreach ($programCourses as $pc) {
            $course = $pc->course;
            if ($course === null || $course->course_type !== 'ELECTIVE') {
                continue;
            }

            $latest = $attemptsByCourse->get($course->id, collect())->last();
            if ($latest !== null && (float) $latest->grade_point > 0.0) {
                $totals[$course->level_id] = ($totals[$course->level_id] ?? 0) + $course->credit_units;
            }
        }

        return $totals;
    }
}
