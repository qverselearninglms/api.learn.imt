<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Result\Grade;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Modules\Result\Requests\ApproveGradeRequest;
use App\Modules\Result\Requests\BulkGradeRequest;
use App\Modules\Result\Requests\CreateGradeRequest;
use App\Modules\Result\Requests\PublishResultsRequest;
use App\Modules\Result\Requests\UpdateGradeRequest;
use App\Modules\Result\Services\PublishService;
use App\Modules\Result\Services\ResultScope;
use App\Modules\Result\Services\ResultService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Grade endpoints. Results-from-Moodle (contract C2.1): tutors no longer write
 * scores here — create/bulk/update/submit are SUPER_ADMIN-only and deprecated;
 * the sheet-level endpoints (ResultSheetController) are the real workflow.
 * Reads are permission-based and scoped (C6); a student only ever receives
 * the PUBLISHED-only StudentGrade shape (C8).
 */
class GradeController extends Controller
{
    public function __construct(
        private readonly ResultService $results,
        private readonly ResultScope $scope,
        private readonly PublishService $publisher,
    ) {
    }

    /** GET /grades — paginated, in scope only, filterable by student/course/semester/status. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->requirePermission($request, 'results.view');
        $tutorView = $this->scope->isTutorOnly($user);

        $query = $this->scopedGrades($user, $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null);
        foreach (['studentId' => 'student_id', 'courseId' => 'course_id', 'semesterId' => 'semester_id', 'status' => 'status'] as $input => $column) {
            if ($request->filled($input)) {
                $query->where($column, $request->query($input));
            }
        }

        // A15 — one exact program (programId) vs. every program under a major program (majorProgramId).
        if ($request->filled('programId')) {
            $query->whereHas('student', fn ($q) => $q->where('program_id', $request->integer('programId')));
        }

        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);
        // Names for the list (2026-11-29): the rows showed only ids, so "—".
        $paginator = $query->with(['student.user', 'course', 'semester.academicSession', 'gradeScale'])->orderByDesc('id')->paginate($perPage);

        $items = collect($paginator->items());
        $outstandingByGradeId = $this->results->outstandingFeesByGradeId($items);

        return response()->json([
            'data' => $items->map(fn (Grade $g) => $this->serialize($g, $outstandingByGradeId[$g->id] ?? false, $tutorView))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    /** GET /grades/{grade} — staff in scope, or the grade's own student (published only). */
    public function show(Request $request, Grade $grade): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        if ($this->isOwnStudent($user, $grade->student_id)) {
            abort_unless($grade->status === 'PUBLISHED', Response::HTTP_NOT_FOUND, 'Grade not found.');

            return response()->json(['data' => $this->serializeForStudent($grade)]);
        }

        $this->requirePermission($request, 'results.view');
        $this->scope->offeringForGrade($user, $grade);
        $hasOutstandingFees = $this->results->outstandingFeesByGradeId([$grade])[$grade->id] ?? false;

        return response()->json(['data' => $this->serialize($grade, $hasOutstandingFees, $this->scope->isTutorOnly($user))]);
    }

    /** GET /grades/student/{studentId} — a student: own PUBLISHED grades (StudentGrade). Staff: in-scope grades. */
    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        if ($this->isOwnStudent($user, $studentId)) {
            $grades = Grade::query()->with(['course', 'semester.academicSession'])->where('student_id', $studentId)->where('status', 'PUBLISHED')->get();

            return response()->json(['data' => $grades->map(fn (Grade $g) => $this->serializeForStudent($g))->values()->all()]);
        }

        abort_if($user->hasAnyRole('student') && ! $user->hasPermission('results.view'), Response::HTTP_FORBIDDEN, 'You are not allowed to view this data.');
        $this->requirePermission($request, 'results.view');

        $grades = $this->scopedGrades($user)->where('student_id', $studentId)->get();
        $outstandingByGradeId = $this->results->outstandingFeesByGradeId($grades);
        $tutorView = $this->scope->isTutorOnly($user);

        return response()->json(['data' => $grades->map(fn (Grade $g) => $this->serialize($g, $outstandingByGradeId[$g->id] ?? false, $tutorView))->values()->all()]);
    }

    /** GET /grades/course/{courseId}/semester/{semesterId} */
    public function byCourseAndSemester(Request $request, int $courseId, int $semesterId): JsonResponse
    {
        $user = $this->requirePermission($request, 'results.view');

        $grades = $this->scopedGrades($user)->where('course_id', $courseId)->where('semester_id', $semesterId)->get();
        $outstandingByGradeId = $this->results->outstandingFeesByGradeId($grades);
        $tutorView = $this->scope->isTutorOnly($user);

        return response()->json(['data' => $grades->map(fn (Grade $g) => $this->serialize($g, $outstandingByGradeId[$g->id] ?? false, $tutorView))->values()->all()]);
    }

    /** A47 §3 — a locked semester rejects direct grade writes; only the adjustment workflow may still change them. */
    private function assertSemesterUnlocked(int $semesterId): void
    {
        $locked = \App\Models\Academic\Semester::query()->whereKey($semesterId)->value('locked_at') !== null;
        if ($locked) {
            throw new \App\Modules\Result\Exceptions\ResultException('SEMESTER_LOCKED', 'This semester is locked; use the grade adjustment workflow instead.', 423);
        }
    }

    /** @deprecated POST /grades — SUPER_ADMIN only; tutors grade in Moodle. */
    public function store(CreateGradeRequest $request): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $this->assertSemesterUnlocked((int) $request->validated('semesterId'));
        $grade = $this->results->createGrade($request->validated(), $admin);
        $hasOutstandingFees = $this->results->outstandingFeesByGradeId([$grade])[$grade->id] ?? false;

        return response()->json(['data' => $this->serialize($grade, $hasOutstandingFees)], Response::HTTP_CREATED);
    }

    /** @deprecated POST /grades/bulk — SUPER_ADMIN only. */
    public function bulkStore(BulkGradeRequest $request): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $payload = $request->validated();
        $this->assertSemesterUnlocked((int) $payload['semesterId']);

        return response()->json(['data' => $this->results->bulkCreateGrades($payload['courseId'], $payload['semesterId'], $payload['grades'], $admin)], Response::HTTP_CREATED);
    }

    /** @deprecated PATCH /grades/{grade} — SUPER_ADMIN only. */
    public function update(UpdateGradeRequest $request, Grade $grade): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $this->assertSemesterUnlocked($grade->semester_id);
        $updated = $this->results->updateGrade($grade, $request->validated(), $admin);
        $hasOutstandingFees = $this->results->outstandingFeesByGradeId([$updated])[$updated->id] ?? false;

        return response()->json(['data' => $this->serialize($updated, $hasOutstandingFees)]);
    }

    /** @deprecated PATCH /grades/{grade}/submit — SUPER_ADMIN only; use POST /results/offerings/:id/submit. */
    public function submit(Request $request, Grade $grade): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $this->assertSemesterUnlocked($grade->semester_id);
        $updated = $this->results->submit($grade, $admin);
        $hasOutstandingFees = $this->results->outstandingFeesByGradeId([$updated])[$updated->id] ?? false;

        return response()->json(['data' => $this->serialize($updated, $hasOutstandingFees)]);
    }

    /** PATCH /grades/{grade}/approve — still used by existing screens; new UI uses the sheet-level endpoint. */
    public function approve(ApproveGradeRequest $request, Grade $grade): JsonResponse
    {
        $approver = $this->requirePermission($request, 'results.approve');
        abort_if($this->scope->isTutorOnly($approver), Response::HTTP_FORBIDDEN, 'Tutors cannot perform this action; grades are entered in Moodle.');
        $this->scope->offeringForGrade($approver, $grade);
        $this->assertSemesterUnlocked($grade->semester_id);
        $updated = $this->results->approve($grade, $approver, $request->validated('remarks'));

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'approvedBy' => $updated->approved_by,
            'approvedAt' => optional($updated->approved_at)?->toISOString(),
        ]);
    }

    /** PATCH /grades/{grade}/reject */
    public function reject(ApproveGradeRequest $request, Grade $grade): JsonResponse
    {
        $approver = $this->requirePermission($request, 'results.approve');
        abort_if($this->scope->isTutorOnly($approver), Response::HTTP_FORBIDDEN, 'Tutors cannot perform this action; grades are entered in Moodle.');
        $this->scope->offeringForGrade($approver, $grade);
        $this->assertSemesterUnlocked($grade->semester_id);
        $updated = $this->results->reject($grade, $approver, $request->validated('remarks'));
        $hasOutstandingFees = $this->results->outstandingFeesByGradeId([$updated])[$updated->id] ?? false;

        return response()->json(['data' => $this->serialize($updated, $hasOutstandingFees)]);
    }

    /**
     * POST /grades/publish/{semesterId} — publishes every APPROVED grade in scope
     * (optionally narrowed by majorProgramId / programId / courseOfferingIds),
     * except students the (per-major-program) fee gate withholds. Idempotent:
     * a second call finds nothing left in APPROVED.
     */
    public function publish(PublishResultsRequest $request, int $semesterId): JsonResponse
    {
        $admin = $this->requirePermission($request, 'results.publish');
        abort_if($this->scope->isTutorOnly($admin), Response::HTTP_FORBIDDEN, 'Tutors cannot perform this action.');

        return response()->json(['data' => $this->publisher->publish($admin, $semesterId, $request->validated())]);
    }

    /**
     * POST /grades/publish/session/{academicSessionId} — B25/brief item 9:
     * the same publish, for a SESSION-structured major program whose
     * session has no semester the caller can name in the path.
     */
    public function publishBySession(PublishResultsRequest $request, int $academicSessionId): JsonResponse
    {
        $admin = $this->requirePermission($request, 'results.publish');
        abort_if($this->scope->isTutorOnly($admin), Response::HTTP_FORBIDDEN, 'Tutors cannot perform this action.');

        $session = \App\Models\Academic\AcademicSession::query()->findOrFail($academicSessionId);
        $semesterId = app(\App\Modules\Academic\Services\SessionSemesterResolver::class)->forSession($session)->id;

        return response()->json(['data' => $this->publisher->publish($admin, $semesterId, $request->validated())]);
    }

    /** @return Builder<Grade> grades whose offering (course, semester) is in the caller's C6 scope. */
    private function scopedGrades(User $user, ?int $majorProgramId = null): Builder
    {
        $offeringIds = $this->scope->offerings($user, $majorProgramId)->select('course_offerings.id');

        return Grade::query()->whereExists(fn ($s) => $s->select(DB::raw(1))->from('course_offerings as co')
            ->whereColumn('co.course_id', 'grades.course_id')->whereColumn('co.semester_id', 'grades.semester_id')->whereIn('co.id', $offeringIds));
    }

    /** Staff Grade shape (C8-compatible, camelCase). $tutorView hides everything but raw scores and flags. */
    private function serialize(Grade $g, bool $hasOutstandingFees = false, bool $tutorView = false): array
    {
        $f = fn ($v) => $v !== null ? (float) $v : null;

        $out = [
            'id' => $g->id,
            'studentId' => $g->student_id,
            'courseId' => $g->course_id,
            'semesterId' => $g->semester_id,
            'source' => $g->source,
            'rawCaScore' => $f($g->raw_ca_score),
            'rawExamScore' => $f($g->raw_exam_score),
            'caScore' => $f($g->ca_score),
            'examScore' => $f($g->exam_score),
            'totalScore' => $f($g->total_score),
            'adjustmentTotal' => (float) $g->adjustment_total,
            'gradeScaleId' => $g->grade_scale_id,
            'gradePoint' => $f($g->grade_point),
            'gradingSchemeId' => $g->grading_scheme_id,
            'flags' => array_values($g->flags ?? []),
            'status' => $g->status,
            'approvedBy' => $g->approved_by,
            'approvedAt' => optional($g->approved_at)?->toISOString(),
            'submittedBy' => $g->submitted_by,
            'submittedAt' => optional($g->submitted_at)?->toISOString(),
            'publishedBy' => $g->published_by,
            'publishedAt' => optional($g->published_at)?->toISOString(),
            'remarks' => $g->remarks,
            'createdAt' => optional($g->created_at)?->toISOString(),
            'hasOutstandingFees' => $hasOutstandingFees,
            'student' => $g->relationLoaded('student') && $g->student !== null ? [
                'matricNumber' => $g->student->matric_number,
                'user' => $g->student->user !== null ? ['firstName' => $g->student->user->first_name, 'lastName' => $g->student->user->last_name, 'email' => $g->student->user->email] : null,
            ] : null,
            'course' => $g->relationLoaded('course') && $g->course !== null ? ['code' => $g->course->code, 'title' => $g->course->title, 'creditUnits' => (int) $g->course->credit_units] : null,
            'semester' => $g->relationLoaded('semester') && $g->semester !== null ? ['name' => $g->semester->name, 'academicSession' => ['name' => $g->semester->academicSession?->name]] : null,
            'gradeScale' => $g->relationLoaded('gradeScale') && $g->gradeScale !== null ? ['grade' => $g->gradeScale->grade, 'gradePoint' => (float) $g->gradeScale->grade_point, 'description' => $g->gradeScale->description] : null,
        ];

        if ($tutorView) {
            $out['gradeScale'] = null;
            foreach (['caScore', 'examScore', 'totalScore', 'gradeScaleId', 'gradePoint', 'remarks'] as $k) {
                $out[$k] = null;
            }
            $out['adjustmentTotal'] = 0.0;
            $out['hasOutstandingFees'] = false;
        }

        return $out;
    }

    /** C8 StudentGrade — the ONLY grade shape a student receives: no raw scores, adjustments or remarks. */
    private function serializeForStudent(Grade $g): array
    {
        $g->loadMissing(['course', 'semester.academicSession', 'gradeScale']);

        return [
            'id' => $g->id,
            'courseCode' => $g->course?->code,
            'courseTitle' => $g->course?->title,
            'creditUnits' => (int) $g->course?->credit_units,
            'semesterId' => $g->semester_id,
            'semesterName' => $g->semester?->name,
            'academicSession' => $g->semester?->academicSession?->name,
            'caScore' => $g->ca_score !== null ? (float) $g->ca_score : null,
            'examScore' => $g->exam_score !== null ? (float) $g->exam_score : null,
            'totalScore' => $g->total_score !== null ? (float) $g->total_score : null,
            'grade' => $g->gradeScale?->grade,
            'gradePoint' => $g->grade_point !== null ? (float) $g->grade_point : null,
            'publishedAt' => optional($g->published_at ?? $g->updated_at)?->toISOString(),
        ];
    }

    private function isOwnStudent(User $user, int $studentId): bool
    {
        return $user->student()->value('id') === $studentId;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** 403 unless the caller holds the named permission (super_admin bypasses). */
    private function requirePermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->hasPermission($permission), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->isSuperAdmin(), Response::HTTP_FORBIDDEN, 'Scores are graded in Moodle; this endpoint is restricted to super admins and deprecated.');

        return $user;
    }
}
