<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\Invoice;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\StudentSessionStanding;
use App\Models\Result\Grade;
use App\Models\User\Student;
use App\Modules\Progression\Support\PromotionEngineInput;

/**
 * Builds one PromotionEngineInput from the database for one student in one
 * source session. The DB-touching counterpart to the pure PromotionEngine
 * (A47 §5). Kept per-student on purpose to stay simple; PromotionRunService
 * eager-loads and chunks to avoid N+1 across a whole run.
 */
class PromotionDataGatherer
{
    public function __construct(
        private readonly CarryoverService $carryovers,
        private readonly RetakeAwareGpaCalculator $gpaCalculator,
    ) {
    }

    /**
     * Two-phase progression (2026-11-24): the B26 missing_grades: "CARRYOVER"
     * plumbing is removed (GRADES_MISSING always blocks the run now), and the
     * student is evaluated at the SOURCE STANDING's level — once phase 1 has
     * run, students.current_level_id is the provisional next level.
     */
    public function gather(Student $student, AcademicSession $sourceSession, PromotionPolicy $policy): PromotionEngineInput
    {
        $standing = StudentSessionStanding::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sourceSession->id)
            ->where('state', 'OPEN')
            ->with('level')
            ->first();

        $hasOpenStanding = $standing !== null;

        if ($standing?->level !== null && (int) $student->current_level_id !== (int) $standing->level_id) {
            // An in-memory copy at the source level (never saved): carryovers, the final-level
            // test and the next level are all judged from where the student actually was.
            $student = clone $student;
            $student->current_level_id = $standing->level_id;
            $student->setRelation('currentLevel', $standing->level);
        }

        $semesterIds = $sourceSession->semesters()->pluck('id')->all();
        [$missingResults, $withheldResult] = $hasOpenStanding
            ? $this->resultCompleteness($student, $semesterIds)
            : [false, false];

        $gpa = null;
        $cgpa = null;
        $creditUnitsEarned = null;
        $outstandingUnits = 0;

        if ($hasOpenStanding && ! $missingResults && ! $withheldResult) {
            $gpa = $this->gpaCalculator->sessionGpa($student, $semesterIds);
            $cgpa = $this->gpaCalculator->cgpa($student, $policy->retake_policy);
            $creditUnitsEarned = $this->gpaCalculator->creditUnitsEarned($student, $policy->retake_policy);
            $outstandingUnits = $this->carryovers->outstandingUnitsTotal($student, $policy);
        }

        $currentLevelValue = $student->currentLevel?->numeric_value ?? 0;
        $durationYears = $student->program?->duration_years ?? 0;

        [$sessionsSpent, $maxSessionsAllowed] = $this->sessionCount($student, $sourceSession, $durationYears, $policy);

        // B25/brief item 9 — a session-only major program (Certificate/
        // Foundational-style) has no per-student level at all
        // (current_level_id is deliberately null for these), so the
        // level-based "final level" test above can never fire and the
        // engine never reaches GRADUATING for them — they'd be stuck
        // requiring a target session to promote into forever, even for a
        // genuinely one-off run. Finality is judged by sessions spent
        // against the programme's duration instead, the same number this
        // engine already uses for the max-sessions/withdraw check below.
        $sessionOnly = (bool) $student->program?->majorProgram?->isSessionOnly();
        $isFinalLevel = $sessionOnly
            ? $durationYears > 0 && $sessionsSpent >= $durationYears
            : $durationYears > 0 && $currentLevelValue >= $durationYears * 100;

        // A session-only student has no level to progress through at all
        // (current_level_id stays null the whole way, per
        // StudentCreationService::createFromProgramChoice()'s own "nothing
        // to derive it from" reasoning) — never look one up for them.
        $nextLevel = $sessionOnly ? null : Level::query()->where('numeric_value', '>', $currentLevelValue)->orderBy('numeric_value')->first();

        [$previousOutcome, $previousRepeatWasProbationDriven] = $this->previousOutcome($student, $sourceSession, $policy);

        [$financialStatus, $outstandingAmount] = $this->financialSnapshot($student, $sourceSession, $standing);

        return new PromotionEngineInput(
            hasOpenStanding: $hasOpenStanding,
            studentStatus: $student->status,
            registrationStatus: $standing?->registration_status,
            missingResults: $missingResults,
            withheldResult: $withheldResult,
            gpa: $gpa,
            cgpa: $cgpa,
            creditUnitsEarned: $creditUnitsEarned,
            outstandingCarryoverUnits: $outstandingUnits,
            sessionsSpent: $sessionsSpent,
            maxSessionsAllowed: $maxSessionsAllowed,
            isFinalLevel: $isFinalLevel,
            previousOutcome: $previousOutcome,
            previousRepeatWasProbationDriven: $previousRepeatWasProbationDriven,
            probationMode: $policy->probation_mode,
            probationCgpaBelow: (float) $policy->probation_cgpa_below,
            withdrawCgpaBelow: (float) $policy->withdraw_cgpa_below,
            maxOutstandingUnitsBeforeRepeat: $policy->max_outstanding_units_before_repeat,
            nextLevelId: $nextLevel?->id,
            financialStatus: $financialStatus,
            outstandingAmount: $outstandingAmount,
            hasNoLevelConcept: $sessionOnly,
        );
    }

    /** @return array{0: bool, 1: bool} [missingResults, withheldResult] */
    private function resultCompleteness(Student $student, array $semesterIds): array
    {
        $offeringIds = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('semester_id', $semesterIds)
            ->where('status', '!=', 'DROPPED')
            ->pluck('offering_id');

        if ($offeringIds->isEmpty()) {
            return [false, false];
        }

        $offerings = CourseOffering::query()->whereIn('id', $offeringIds)->with('resultSheet')->get()->keyBy('id');

        $grades = Grade::query()
            ->where('student_id', $student->id)
            ->whereIn('semester_id', $semesterIds)
            ->whereIn('course_id', $offerings->pluck('course_id'))
            ->get()
            ->keyBy('course_id');

        $missing = false;
        $withheld = false;

        foreach ($offerings as $offering) {
            $grade = $grades->get($offering->course_id);
            $sheetPublished = $offering->resultSheet?->status === 'PUBLISHED';

            if ($grade === null || ! in_array($grade->status, ['APPROVED', 'PUBLISHED'], true)) {
                $missing = true;
                continue;
            }

            if ($sheetPublished && $grade->status !== 'PUBLISHED') {
                $withheld = true;
            }
        }

        return [$missing, $withheld];
    }

    /** @return array{0: int, 1: int} [sessionsSpent, maxSessionsAllowed] */
    private function sessionCount(Student $student, AcademicSession $sourceSession, int $durationYears, PromotionPolicy $policy): array
    {
        // Two-phase progression (2026-11-24): only sessions up to the source one count — phase 1
        // has already given the student a (provisional) standing in the NEXT session.
        $fromStandings = StudentSessionStanding::query()
            ->where('student_id', $student->id)
            ->where('state', '!=', 'VOIDED')
            ->whereHas('academicSession', fn ($q) => $q->where('start_date', '<=', $sourceSession->start_date))
            ->distinct('academic_session_id')
            ->count('academic_session_id');

        $fromAdmission = AcademicSession::query()
            ->where('major_program_id', $sourceSession->major_program_id)
            ->where('start_date', '<=', $sourceSession->start_date)
            ->when($student->admission_date !== null, fn ($q) => $q->where('start_date', '>=', $student->admission_date))
            ->count();

        return [max($fromStandings, $fromAdmission, 1), $durationYears + $policy->max_extra_sessions];
    }

    /** @return array{0: ?string, 1: bool} [previousOutcome, previousRepeatWasProbationDriven] */
    private function previousOutcome(Student $student, AcademicSession $sourceSession, PromotionPolicy $policy): array
    {
        $previous = StudentSessionStanding::query()
            ->where('student_id', $student->id)
            ->where('state', 'FINALIZED')
            ->whereHas('academicSession', fn ($q) => $q->where('start_date', '<', $sourceSession->start_date))
            ->orderByDesc('academic_session_id')
            ->first();

        if ($previous === null) {
            return [null, false];
        }

        $wasProbationDriven = $previous->outcome === 'REPEAT_LEVEL'
            && $previous->cgpa !== null
            && (float) $previous->cgpa < (float) $policy->probation_cgpa_below;

        return [$previous->outcome, $wasProbationDriven];
    }

    /** @return array{0: string, 1: ?string} [financialStatus, outstandingAmount] */
    private function financialSnapshot(Student $student, AcademicSession $sourceSession, ?StudentSessionStanding $standing): array
    {
        $balance = Invoice::query()
            ->where('student_id', $student->id)
            ->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])
            ->whereHas('session', fn ($q) => $q->where('start_date', '<=', $sourceSession->start_date))
            ->get()
            ->sum(fn (Invoice $i) => (float) $i->amount - (float) ($i->amount_paid ?? 0));

        if ($balance <= 0) {
            return ['CLEARED', null];
        }

        if ($standing?->hasDebtOverride()) {
            return ['OWING_ALLOWED', number_format($balance, 2, '.', '')];
        }

        return ['OWING', number_format($balance, 2, '.', '')];
    }
}
