<?php

namespace App\Modules\Result\Services;

use App\Models\Academic\Semester;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Notification\NotificationTemplate;
use App\Models\Payment\Invoice;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * result_README.md. Score computation, grade-scale auto-assignment, the
 * DRAFT->SUBMITTED->APPROVED->PUBLISHED workflow, and CGPA calculation.
 * Multi-Structure Portal restructure — score computation and post-publish
 * aggregate recompute (CgpaHistory vs. TermResultSummary) are delegated
 * to GradingEngineService, which branches by the student's Program's
 * GradingScheme; every existing student (grading_scheme_id = null)
 * behaves exactly as before.
 */
class ResultService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly NotificationService $notification,
        private readonly GradingEngineService $gradingEngine,
        private readonly FeeGate $feeGate,
    ) {
    }

    /**
     * Batch-computes fee-outstanding status per grade id (one query per
     * academic session, not N+1). Results-from-Moodle contract C7: a student
     * "has outstanding fees" when they hold a PENDING/PARTIALLY_PAID/OVERDUE
     * invoice for the semester's academic session whose fee type is_mandatory
     * (was: category = TUITION). This is the informational flag on every
     * staff Grade; whether it WITHHOLDS at publish is the per-major-program
     * result_policies.fee_gate_enabled (see PublishService).
     *
     * @param iterable<Grade> $grades
     * @return array<int, bool>
     */
    public function outstandingFeesByGradeId(iterable $grades): array
    {
        $grades = $grades instanceof Collection ? $grades : collect($grades);
        if ($grades->isEmpty()) {
            return [];
        }

        $sessionIdBySemesterId = Semester::query()->whereIn('id', $grades->pluck('semester_id')->unique())->pluck('academic_session_id', 'id');

        $debtors = [];
        foreach ($sessionIdBySemesterId->unique() as $sessionId) {
            $debtors[$sessionId] = $this->feeGate->indebtedStudents((int) $sessionId, $grades->pluck('student_id'));
        }

        return $grades->mapWithKeys(function (Grade $g) use ($sessionIdBySemesterId, $debtors) {
            $sessionId = $sessionIdBySemesterId->get($g->semester_id);

            return [$g->id => $sessionId !== null && isset($debtors[$sessionId][$g->student_id])];
        })->all();
    }

    /**
     * result_workflow.md §1 — lecturer must teach the course's offering this
     * semester, and the student must actually be enrolled in it.
     */
    public function createGrade(array $payload, User $lecturer): Grade
    {
        $offering = CourseOffering::query()
            ->where('course_id', $payload['courseId'])
            ->where('semester_id', $payload['semesterId'])
            ->first();
        abort_if($offering === null, Response::HTTP_NOT_FOUND, 'No offering found for this course in this semester.');

        // Deprecated write path (tutors grade in Moodle): only a super admin reaches
        // this now, so the "you teach this offering" rule is bypassed for them.
        if (! $lecturer->isSuperAdmin()) {
            $lecturerProfileId = $lecturer->loadMissing('lecturer')->lecturer?->id;
            $teachesCourse = $lecturerProfileId !== null && CourseOfferingLecturer::query()
                ->where('offering_id', $offering->id)
                ->where('lecturer_id', $lecturerProfileId)
                ->exists();
            abort_unless($teachesCourse, Response::HTTP_FORBIDDEN, 'You are not assigned to teach this course offering.');
        }

        $enrolled = StudentEnrollment::query()
            ->where('student_id', $payload['studentId'])
            ->where('offering_id', $offering->id)
            ->where('status', 'ENROLLED')
            ->exists();
        abort_unless($enrolled, Response::HTTP_BAD_REQUEST, 'Student is not enrolled in this course offering.');

        if (Grade::query()->where('student_id', $payload['studentId'])->where('course_id', $payload['courseId'])->where('semester_id', $payload['semesterId'])->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'A grade already exists for this student/course/semester.');
        }

        $student = Student::query()->findOrFail($payload['studentId']);
        $computed = $this->gradingEngine->computeScore($student, $payload['caScore'] ?? null, $payload['examScore'] ?? null);

        $grade = Grade::query()->create([
            'student_id' => $payload['studentId'],
            'course_id' => $payload['courseId'],
            'semester_id' => $payload['semesterId'],
            'ca_score' => $payload['caScore'] ?? null,
            'exam_score' => $payload['examScore'] ?? null,
            'total_score' => $computed['totalScore'],
            'grade_scale_id' => $computed['gradeScaleId'],
            'grade_point' => $computed['gradePoint'],
            'status' => 'DRAFT',
            'source' => 'MANUAL',
        ]);
        ResultSheet::forOffering($offering->id)->syncStatusFromGrades();

        $this->audit->log(['userId' => $lecturer->id, 'action' => 'CREATE', 'entityType' => 'Grade', 'entityId' => $grade->id, 'newValues' => $grade->only(['ca_score', 'exam_score', 'total_score', 'grade_scale_id', 'grade_point', 'status'])]);

        return $grade;
    }

    /**
     * @param array<int, array<string, mixed>> $grades
     * @return array{submitted: int, errors: array<int, array{studentId: int, message: string}>}
     */
    public function bulkCreateGrades(int $courseId, int $semesterId, array $grades, User $lecturer): array
    {
        $submitted = 0;
        $errors = [];

        foreach ($grades as $g) {
            try {
                $this->createGrade([
                    'studentId' => $g['studentId'],
                    'courseId' => $courseId,
                    'semesterId' => $semesterId,
                    'caScore' => $g['caScore'] ?? null,
                    'examScore' => $g['examScore'] ?? null,
                ], $lecturer);
                $submitted++;
            } catch (HttpException $e) {
                $errors[] = ['studentId' => $g['studentId'], 'message' => $e->getMessage()];
            }
        }

        Log::info('Bulk grades submitted', ['courseId' => $courseId, 'semesterId' => $semesterId, 'submitted' => $submitted, 'errors' => count($errors)]);

        return ['submitted' => $submitted, 'errors' => $errors];
    }

    public function updateGrade(Grade $grade, array $payload, User $lecturer): Grade
    {
        abort_unless($grade->status === 'DRAFT', Response::HTTP_BAD_REQUEST, 'Only DRAFT grades can be edited.');

        $caScore = array_key_exists('caScore', $payload) ? $payload['caScore'] : $grade->ca_score;
        $examScore = array_key_exists('examScore', $payload) ? $payload['examScore'] : $grade->exam_score;
        $computed = $this->gradingEngine->computeScore($grade->student, $caScore, $examScore);

        $old = $grade->only(['ca_score', 'exam_score', 'total_score', 'grade_scale_id', 'grade_point']);

        $grade->update([
            'ca_score' => $caScore,
            'exam_score' => $examScore,
            'total_score' => $computed['totalScore'],
            'grade_scale_id' => $computed['gradeScaleId'],
            'grade_point' => $computed['gradePoint'],
        ]);

        $this->audit->log(['userId' => $lecturer->id, 'action' => 'UPDATE', 'entityType' => 'Grade', 'entityId' => $grade->id, 'oldValues' => $old, 'newValues' => $grade->only(['ca_score', 'exam_score', 'total_score', 'grade_scale_id', 'grade_point'])]);

        return $grade->fresh();
    }

    public function submit(Grade $grade, User $lecturer): Grade
    {
        abort_unless($grade->status === 'DRAFT', Response::HTTP_BAD_REQUEST, 'Only DRAFT grades can be submitted.');

        $old = $grade->only(['status']);
        $grade->update(['status' => 'SUBMITTED']);
        $this->audit->log(['userId' => $lecturer->id, 'action' => 'UPDATE', 'entityType' => 'Grade', 'entityId' => $grade->id, 'oldValues' => $old, 'newValues' => ['status' => 'SUBMITTED']]);
        $this->syncSheet($grade);

        return $grade->fresh();
    }

    public function approve(Grade $grade, User $approver, ?string $remarks): Grade
    {
        abort_unless($grade->status === 'SUBMITTED', Response::HTTP_BAD_REQUEST, 'Only SUBMITTED grades can be approved.');

        $old = $grade->only(['status', 'remarks']);

        $grade->update([
            'status' => 'APPROVED',
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'remarks' => $remarks,
        ]);

        $this->audit->log(['userId' => $approver->id, 'action' => 'APPROVE', 'entityType' => 'Grade', 'entityId' => $grade->id, 'oldValues' => $old, 'newValues' => $grade->only(['status', 'approved_by', 'approved_at', 'remarks'])]);
        Log::info('Grade approved', ['gradeId' => $grade->id, 'approverId' => $approver->id]);
        $this->syncSheet($grade);

        return $grade->fresh();
    }

    public function reject(Grade $grade, User $approver, ?string $remarks): Grade
    {
        abort_unless($grade->status === 'SUBMITTED', Response::HTTP_BAD_REQUEST, 'Only SUBMITTED grades can be rejected.');

        $old = $grade->only(['status', 'remarks']);

        $grade->update(['status' => 'DRAFT', 'remarks' => $remarks]);

        $this->audit->log(['userId' => $approver->id, 'action' => 'REJECT', 'entityType' => 'Grade', 'entityId' => $grade->id, 'oldValues' => $old, 'newValues' => $grade->only(['status', 'remarks'])]);
        Log::info('Grade rejected back to draft', ['gradeId' => $grade->id, 'approverId' => $approver->id]);
        $this->syncSheet($grade);

        return $grade->fresh();
    }

    /** Keeps the offering's result_sheets status consistent (= lowest grade status) after a per-grade transition. */
    private function syncSheet(Grade $grade): void
    {
        $offeringId = CourseOffering::query()->where('course_id', $grade->course_id)->where('semester_id', $grade->semester_id)->value('id');
        if ($offeringId !== null) {
            ResultSheet::forOffering($offeringId)->syncStatusFromGrades();
        }
    }

    /**
     * result_README.md "CGPA calculation: weighted average of grade points ×
     * credit units across all semesters." Delegates to GradingEngineService
     * so this manual endpoint and publish-time auto-recompute share one
     * implementation.
     */
    public function calculateCgpa(int $studentId, int $semesterId, User $actor): CgpaHistory
    {
        return $this->gradingEngine->recomputeCgpa($studentId, $semesterId, $actor);
    }
}
