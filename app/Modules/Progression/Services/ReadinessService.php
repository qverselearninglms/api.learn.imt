<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\FeeType;
use App\Models\Progression\PromotionRun;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustment;
use App\Models\Result\GradePullJob;
use App\Models\Result\ResultSheet;

/**
 * Session promotion (A47) §3-4 — the semester rollover and session close
 * readiness checklists. Every check is an aggregate query; never loop over
 * students in PHP.
 */
class ReadinessService
{
    /** @return array{ready: bool, blockers: list<array{code: string, message: string, count: int, context: array}>, warnings: list<array>} */
    public function semesterRollover(Semester $semester, ?int $workingMajorProgramId = null): array
    {
        // Production 2026-11-19: a session for all programmes has no major
        // program, and (int) null = 0 made forMajorProgram(0) insert a policy
        // for a major program that doesn't exist -> "Server Error". Now: the
        // session's own major program, else the one the admin is working in
        // (the page sends it), else every programme in the semester.
        $majorProgramId = $semester->academicSession->major_program_id !== null
            ? (int) $semester->academicSession->major_program_id
            : $workingMajorProgramId;
        $offeringIds = $majorProgramId !== null
            ? $this->offeringIdsForMajorProgram($semester->id, $majorProgramId)
            : CourseOffering::query()->where('semester_id', $semester->id)->pluck('id');

        $blockers = [];
        $warnings = [];

        $runningPulls = GradePullJob::query()->where('semester_id', $semester->id)->whereIn('status', ['QUEUED', 'RUNNING'])->count();
        if ($runningPulls > 0) {
            $blockers[] = $this->item('GRADE_PULL_RUNNING', "{$runningPulls} grade pull job(s) still running", $runningPulls);
        }

        $missing = $this->missingApprovedGrades($offeringIds, [$semester->id]);
        if ($missing['count'] > 0) {
            $blockers[] = $this->item('GRADES_MISSING', "{$missing['count']} enrolled student(s) have no approved-or-better grade", $missing['count'], ['studentIds' => $missing['studentIds'], 'offeringIds' => $missing['offeringIds']]);
        }

        $pendingAdjustments = GradeAdjustment::query()
            ->where('status', 'PENDING_APPROVAL')
            ->whereHas('grade', fn ($q) => $q->where('semester_id', $semester->id))
            ->count();
        if ($pendingAdjustments > 0) {
            $blockers[] = $this->item('GRADE_ADJUSTMENTS_PENDING', "{$pendingAdjustments} grade adjustment(s) pending approval", $pendingAdjustments);
        }

        // Two-phase progression (2026-11-24) — this checklist is now ENFORCED by
        // POST /semesters/{id}/lock ("finalize a semester's results"), and every
        // result sheet must be PUBLISHED: the policy flag
        // require_published_results_before_next_semester is deprecated and ignored
        // (moving on to the next semester no longer waits for this at all).
        $notPublished = ResultSheet::query()->whereIn('course_offering_id', $offeringIds)->where('status', '!=', 'PUBLISHED')->pluck('id');
        if ($notPublished->isNotEmpty()) {
            $blockers[] = $this->item('RESULT_SHEETS_NOT_APPROVED', "{$notPublished->count()} result sheet(s) not yet published", $notPublished->count(), ['sheetIds' => $notPublished->values()->all()]);
        }

        if ($semester->is_active) {
            $warnings[] = $this->item('SEMESTER_STILL_ACTIVE', 'This is still the active semester; finalizing freezes its results while students are in it', 1, ['semesterId' => $semester->id]);
        }

        return ['ready' => $blockers === [], 'blockers' => $blockers, 'warnings' => $warnings];
    }

    /**
     * Two-phase progression (2026-11-24) — phase 2b, "promote students". The
     * source session no longer has to be locked first (SESSION_NOT_LOCKED is
     * gone: the commit locks it itself), every result sheet must be PUBLISHED,
     * GRADES_MISSING always blocks (the B26 missing_grades: "CARRYOVER" option
     * was removed), and the target session must already have been opened by
     * phase 1 (NEXT_SESSION_NOT_OPEN).
     *
     * @param ?int $ignoreRunId the run being committed: its own COMMITTING status must not count as RUN_ALREADY_ACTIVE.
     * @return array{ready: bool, blockers: list<array>, warnings: list<array>}
     */
    public function sessionClose(AcademicSession $source, ?AcademicSession $target, ?int $ignoreRunId = null): array
    {
        $blockers = [];
        $warnings = [];

        $semesters = $source->semesters()->get();
        $semesterIds = $semesters->pluck('id');
        // A47/B20 — a semester's offerings can span courses that belong to programs under a
        // DIFFERENT major program than the session itself (the deployment's real data has every
        // major program's courses sitting inside one shared session's semesters, per B20 item 3).
        // Promotion is per major program, so only offerings whose course's own programs include
        // the SOURCE session's major program count toward readiness here — never every offering
        // that merely happens to share a semester row.
        $offeringIds = $this->offeringIdsForMajorProgram($semesterIds, (int) $source->major_program_id);

        // Code kept as RESULT_SHEETS_NOT_APPROVED so the UI's existing links still work; it now means "not published".
        $notPublished = ResultSheet::query()->whereIn('course_offering_id', $offeringIds)->where('status', '!=', 'PUBLISHED')->pluck('id');
        if ($notPublished->isNotEmpty()) {
            $blockers[] = $this->item('RESULT_SHEETS_NOT_APPROVED', "{$notPublished->count()} result sheet(s) are not published", $notPublished->count(), ['sheetIds' => $notPublished->values()->all()]);
        }

        $missing = $this->missingApprovedGrades($offeringIds, $semesterIds->all());
        if ($missing['count'] > 0) {
            $blockers[] = $this->item(
                'GRADES_MISSING',
                "{$missing['count']} enrolled student(s) have no approved-or-better grade",
                $missing['count'],
                ['studentIds' => $missing['studentIds'], 'offeringIds' => $missing['offeringIds']]
            );
        }

        $pendingAdjustments = GradeAdjustment::query()->where('status', 'PENDING_APPROVAL')->whereHas('grade', fn ($q) => $q->whereIn('semester_id', $semesterIds))->count();
        if ($pendingAdjustments > 0) {
            $blockers[] = $this->item('GRADE_ADJUSTMENTS_PENDING', "{$pendingAdjustments} grade adjustment(s) pending approval", $pendingAdjustments);
        }

        $runningPulls = GradePullJob::query()->whereIn('semester_id', $semesterIds)->whereIn('status', ['QUEUED', 'RUNNING'])->count();
        if ($runningPulls > 0) {
            $blockers[] = $this->item('GRADE_PULL_RUNNING', "{$runningPulls} grade pull job(s) still running", $runningPulls);
        }

        // B20.1 — this must be scoped by offeringIds (already major-program-scoped above), not
        // semesterIds: every major program's offerings currently sit inside one shared session's
        // semesters (B20.3), so counting by semesterId alone pulled in every other major program's
        // students too, inflating CGPA_NOT_COMPUTED far past the session's own student count.
        $enrolledStudentIds = StudentEnrollment::query()->whereIn('offering_id', $offeringIds)->where('status', '!=', 'DROPPED')->distinct('student_id')->pluck('student_id');
        $missingCgpa = $enrolledStudentIds->diff(CgpaHistory::query()->whereIn('semester_id', $semesterIds)->whereIn('student_id', $enrolledStudentIds)->pluck('student_id'));
        if ($missingCgpa->isNotEmpty()) {
            $blockers[] = $this->item('CGPA_NOT_COMPUTED', "{$missingCgpa->count()} student(s) have no CGPA computed for this session", $missingCgpa->count(), ['studentIds' => $missingCgpa->values()->all()]);
        }

        // B25/brief item 9 — a SESSION-structured major program (Certificate/
        // Foundational-style) may run as a one-off session with no
        // continuation: closing it should end in COMPLETED/GRADUATING, not
        // require a target session to promote into, and it only ever has
        // its own one auto-managed semester, never two.
        $sessionOnly = $source->majorProgram?->isSessionOnly() ?? false;

        if ($target === null) {
            if (! $sessionOnly) {
                $blockers[] = $this->item('TARGET_SESSION_INCOMPLETE', 'The target session does not exist', 1);
            }
        } else {
            // Phase 1 must have opened the next session first (it creates the provisional standings
            // the commit reconciles); a target that isn't active yet means it hasn't.
            if (! $target->is_active) {
                $blockers[] = $this->item('NEXT_SESSION_NOT_OPEN', "{$target->name} has not been opened yet; move students on to it before promoting", 1, ['targetSessionId' => $target->id]);
            }

            $targetSemesters = $target->semesters()->count();
            if (! $sessionOnly && $targetSemesters < 2) {
                $blockers[] = $this->item('TARGET_SESSION_INCOMPLETE', 'The target session does not have two semesters', 1, ['targetSessionId' => $target->id]);
            }

            $targetOfferingIds = $this->offeringIdsForMajorProgram($target->semesters()->pluck('id'), (int) $target->major_program_id);
            if ($targetOfferingIds->isEmpty()) {
                $blockers[] = $this->item('TARGET_OFFERINGS_MISSING', 'The target session has no course offerings yet', 1, ['targetSessionId' => $target->id]);
            }

            $activeFeeTypes = FeeType::query()->where('is_active', true)
                ->where(function ($q) use ($target) {
                    $q->whereNull('major_program_id')->orWhere('major_program_id', $target->major_program_id);
                })
                ->where(function ($q) use ($target) {
                    $q->whereNull('session_id')->orWhere('session_id', $target->id);
                })->count();
            if ($activeFeeTypes === 0) {
                $blockers[] = $this->item('TARGET_FEE_TYPES_MISSING', 'No active fee types are configured for the target session', 1, ['targetSessionId' => $target->id]);
            }
        }

        $activeRun = PromotionRun::query()
            ->where('major_program_id', $source->major_program_id)
            ->whereIn('status', ['QUEUED', 'PREVIEWING', 'PREVIEW_READY', 'COMMITTING'])
            ->when($ignoreRunId !== null, fn ($q) => $q->where('id', '!=', $ignoreRunId))
            ->first();
        if ($activeRun !== null) {
            $blockers[] = $this->item('RUN_ALREADY_ACTIVE', 'Another promotion run for this major program is already in progress', 1, ['runId' => $activeRun->id]);
        }

        return ['ready' => $blockers === [], 'blockers' => $blockers, 'warnings' => $warnings];
    }

    /**
     * Two-phase progression (2026-11-24) — phase 1, "open the next session".
     * Structural problems only: grades are NEVER checked here (grading of the
     * source session carries on after the move; unpublished sheets are only an
     * informational warning). $alreadyTransitioned = phase 1 already ran for this
     * (source, target) pair, so a re-run (to top up provisional standings) is
     * allowed even though the source is no longer active.
     *
     * @return array{ready: bool, blockers: list<array>, warnings: list<array>}
     */
    public function sessionOpen(AcademicSession $target, AcademicSession $source, ?int $majorProgramId, bool $alreadyTransitioned = false): array
    {
        $blockers = [];
        $warnings = [];

        if ($source->id === $target->id) {
            $blockers[] = $this->item('SAME_SESSION', 'The session to open is the session students are moving on from', 1);
        }

        if (! $source->is_active && ! $alreadyTransitioned) {
            $blockers[] = $this->item('SOURCE_NOT_ACTIVE', "{$source->name} is not the active session, so there is nothing to move students on from", 1, ['sourceSessionId' => $source->id]);
        }

        if (! $target->is_active && $target->end_date !== null && $target->end_date->isPast()) {
            $blockers[] = $this->item('SESSION_ENDED', "{$target->name} ended on {$target->end_date->toDateString()} and can't be opened", 1, ['targetSessionId' => $target->id]);
        }

        $sessionOnly = $target->majorProgram?->isSessionOnly() ?? false;
        $targetSemesterIds = $target->semesters()->pluck('id');
        // A SESSION-structured major program gets its one auto-managed semester on activation (B25).
        if ($targetSemesterIds->isEmpty() && ! $sessionOnly) {
            $blockers[] = $this->item('TARGET_NO_SEMESTERS', "{$target->name} has no semesters yet", 1, ['targetSessionId' => $target->id]);
        }

        if ($majorProgramId !== null) {
            if ($this->offeringIdsForMajorProgram($targetSemesterIds, $majorProgramId)->isEmpty()) {
                $warnings[] = $this->item('TARGET_OFFERINGS_MISSING', "{$target->name} has no course offerings yet; students can't register until there are", 1, ['targetSessionId' => $target->id]);
            }
        }

        $activeFeeTypes = FeeType::query()->where('is_active', true)
            ->when($majorProgramId !== null, fn ($q) => $q->where(fn ($qq) => $qq->whereNull('major_program_id')->orWhere('major_program_id', $majorProgramId)))
            ->where(fn ($q) => $q->whereNull('session_id')->orWhere('session_id', $target->id))
            ->count();
        if ($activeFeeTypes === 0) {
            $warnings[] = $this->item('TARGET_FEE_TYPES_MISSING', 'No active fee types are configured for the session; no invoices will be generated', 1, ['targetSessionId' => $target->id]);
        }

        // 2026-11-28: students with no record in the source session (moving on gives them one).
        $missing = app(SourceStandingService::class)->countMissing($source, $target, $majorProgramId);
        if ($missing > 0) {
            $warnings[] = $this->item('STUDENTS_WITHOUT_RECORD', "{$missing} student(s) have no record in {$source->name}; moving on records them at their current level and moves them up", $missing, ['sourceSessionId' => $source->id]);
        }

        $sourceOfferingIds = $majorProgramId !== null
            ? $this->offeringIdsForMajorProgram($source->semesters()->pluck('id'), $majorProgramId)
            : CourseOffering::query()->whereIn('semester_id', $source->semesters()->pluck('id'))->pluck('id');
        $openSheets = ResultSheet::query()->whereIn('course_offering_id', $sourceOfferingIds)->where('status', '!=', 'PUBLISHED')->count();
        if ($openSheets > 0) {
            $warnings[] = $this->item('GRADING_STILL_OPEN', "{$openSheets} result sheet(s) of {$source->name} are not yet published; grading continues after the move", $openSheets, ['sourceSessionId' => $source->id]);
        }

        return ['ready' => $blockers === [], 'blockers' => $blockers, 'warnings' => $warnings];
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function offeringIdsForMajorProgram($semesterIds, int $majorProgramId)
    {
        // Never (array) cast a Collection here — that wraps its internal properties instead of
        // flattening its items, which Laravel's whereIn() then rejects as a "nested array".
        $ids = $semesterIds instanceof \Illuminate\Support\Collection ? $semesterIds->all() : (array) $semesterIds;

        return CourseOffering::query()
            ->whereIn('semester_id', $ids)
            ->whereHas('course.programCourses.program', fn ($q) => $q->where('major_program_id', $majorProgramId))
            ->pluck('id');
    }

    /**
     * B26 — returns not just the count but the affected students and offerings, so a
     * GRADES_MISSING finding's context can list them (for both the readiness UI and, when
     * missing_grades: "CARRYOVER" is chosen, for the engine to carry those exact pairs forward).
     *
     * @return array{count: int, studentIds: list<int>, offeringIds: list<int>}
     */
    private function missingApprovedGrades($offeringIds, $semesterIds): array
    {
        $enrolled = StudentEnrollment::query()
            ->whereIn('offering_id', $offeringIds)
            ->where('status', '!=', 'DROPPED')
            ->with('offering')
            ->get();

        if ($enrolled->isEmpty()) {
            return ['count' => 0, 'studentIds' => [], 'offeringIds' => []];
        }

        $courseIds = $enrolled->pluck('offering.course_id')->unique();
        $graded = Grade::query()
            ->whereIn('semester_id', (array) $semesterIds)
            ->whereIn('course_id', $courseIds)
            ->whereIn('status', ['APPROVED', 'PUBLISHED'])
            ->get()
            ->keyBy(fn (Grade $g) => $g->student_id . ':' . $g->course_id);

        $missing = $enrolled->filter(fn (StudentEnrollment $e) => ! $graded->has($e->student_id . ':' . $e->offering->course_id));

        return [
            'count' => $missing->count(),
            'studentIds' => $missing->pluck('student_id')->unique()->values()->all(),
            'offeringIds' => $missing->pluck('offering_id')->unique()->values()->all(),
        ];
    }

    /** @return array{code: string, message: string, count: int, context: array|\stdClass} */
    private function item(string $code, string $message, int $count, array $context = []): array
    {
        // B19.2 — PHP serializes an empty array as JSON `[]`; every other resource in this API
        // uses `{}` for an empty object. Cast only when empty so a populated context keeps its
        // real array/object shape per key (e.g. {"sheetIds": [1,2]}).
        return ['code' => $code, 'message' => $message, 'count' => $count, 'context' => $context === [] ? (object) [] : $context];
    }
}
