<?php

namespace App\Modules\ExamClearance\Controllers;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\ExamClearance\Models\ExamClearanceLmsGroup;
use App\Modules\ExamClearance\Models\ExamClearanceOverride;
use App\Modules\ExamClearance\Requests\ExamClearanceLmsSyncRequest;
use App\Modules\ExamClearance\Requests\ListExamClearanceRequest;
use App\Modules\ExamClearance\Requests\StoreExamClearanceOverrideRequest;
use App\Modules\ExamClearance\Services\ExamClearanceLmsSyncService;
use App\Modules\ExamClearance\Services\ExamClearanceService;
use App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher;
use App\Modules\Progression\Controllers\ProgressionBaseController;
use App\Modules\Progression\Exceptions\ProgressionException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Exam clearance (tuition) + Moodle exam lock —
 * docs/two-phase-progression/API_CONTRACTS.md §6. Reuses the progression
 * guards (permission checks, major-program scope) by extending
 * ProgressionBaseController, and its ProgressionException error shape.
 */
class ExamClearanceController extends ProgressionBaseController
{
    public function __construct(
        private readonly ExamClearanceService $clearance,
        private readonly ExamClearanceLmsSyncService $lmsSync,
        private readonly ExamClearanceSyncDispatcher $dispatcher,
        private readonly AuditService $audit,
    ) {
    }

    /** GET /me/exam-clearance?semester_id= */
    public function me(Request $request): JsonResponse
    {
        $user = $this->needStudentSelf($request);
        /** @var Student $student */
        $student = $user->student;
        $semester = $this->semesterFor($request, $student);

        return response()->json(['data' => $this->clearance->forStudent($student, $semester)]);
    }

    /** GET /students/{studentId}/exam-clearance?semester_id= */
    public function forStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.view');
        $student = Student::query()->with('program')->findOrFail($studentId);
        $this->assertMajorProgramInScope($user, $this->majorProgramOf($student));
        $semester = $this->semesterFor($request, $student);

        return response()->json(['data' => $this->clearance->forStudent($student, $semester)]);
    }

    /** GET /exam-clearance — paginated list + summary. */
    public function index(ListExamClearanceRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.view');
        [$semester, $filters] = $this->listFilters($request, $user);

        $page = max(1, (int) $request->integer('page', 1));
        $limit = min(200, max(1, (int) $request->integer('limit', 20)));

        return response()->json($this->clearance->listForSemester($semester, $filters, $page, $limit));
    }

    /** GET /exam-clearance/export — same filters as index, every row, CSV. */
    public function export(ListExamClearanceRequest $request): StreamedResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.view');
        [$semester, $filters] = $this->listFilters($request, $user);

        $rows = $this->clearance->allForSemester($semester, $filters);
        if (! empty($filters['status'])) {
            $rows = array_values(array_filter($rows, fn (array $row) => $row['status'] === $filters['status']));
        }

        $filename = 'exam-clearance-' . preg_replace('/[^A-Za-z0-9]+/', '-', $semester->academicSession->name . '-' . $semester->name) . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reg number', 'Name', 'Program', 'Level', 'Session', 'Semester', 'Status', 'Rule', 'Required %', 'Paid %',
                'Session tuition', 'Session paid', 'Session balance', 'Prior outstanding', 'Amount to clear', 'Reasons', 'Override reason', 'LMS locked']);
            foreach ($rows as $row) {
                $prior = array_sum(array_map(fn (array $p) => (float) $p['balance'], $row['prior_outstanding']));
                fputcsv($out, [
                    $row['student']['reg_number'], $row['student']['name'], $row['student']['program'], $row['student']['level'],
                    $row['semester']['session_name'], $row['semester']['name'], $row['status'], $row['rule'], $row['required_percent'], $row['paid_percent'],
                    $row['session_tuition']['amount'], $row['session_tuition']['paid'], $row['session_tuition']['balance'],
                    number_format($prior, 2, '.', ''), $row['amount_to_clear'],
                    implode('; ', array_map(fn (array $r) => $r['code'], $row['reasons'])),
                    $row['override']['reason'] ?? '', $row['lms_locked'] ? 'yes' : 'no',
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** POST /exam-clearance/overrides — 409 OVERRIDE_EXISTS when one is already live. */
    public function storeOverride(StoreExamClearanceOverrideRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.override');
        $data = $request->validated();
        $student = Student::query()->with('program')->findOrFail((int) $data['student_id']);
        $this->assertMajorProgramInScope($user, $this->majorProgramOf($student));
        $semester = Semester::query()->with('academicSession')->findOrFail((int) $data['semester_id']);

        try {
            $override = DB::transaction(function () use ($student, $semester, $data, $user) {
                $exists = ExamClearanceOverride::query()->where('student_id', $student->id)->where('semester_id', $semester->id)->lockForUpdate()->exists();
                if ($exists) {
                    throw ProgressionException::make('OVERRIDE_EXISTS', 'This student already has an exam clearance override for this semester.', [], Response::HTTP_CONFLICT);
                }

                return ExamClearanceOverride::query()->create([
                    'student_id' => $student->id,
                    'semester_id' => $semester->id,
                    'reason' => trim((string) $data['reason']),
                    'created_by' => $user->id,
                ]);
            });
        } catch (QueryException $e) {
            // Two admins at once: the active-row unique index caught the second.
            if (str_contains($e->getMessage(), 'exam_clearance_overrides_active_unique')) {
                throw ProgressionException::make('OVERRIDE_EXISTS', 'This student already has an exam clearance override for this semester.', [], Response::HTTP_CONFLICT);
            }
            throw $e;
        }

        $this->audit->log(['userId' => $user->id, 'action' => 'CREATE', 'entityType' => 'ExamClearanceOverride', 'entityId' => $override->id,
            'newValues' => ['student_id' => $student->id, 'semester_id' => $semester->id, 'reason' => $override->reason]]);
        $this->dispatcher->afterOverrideChanged($student->id, $semester->id);

        return response()->json(['data' => $this->clearance->forStudent($student, $semester)], Response::HTTP_CREATED);
    }

    /** DELETE /exam-clearance/overrides/{id} — soft delete; returns the recomputed clearance. */
    public function destroyOverride(Request $request, int $id): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.override');
        $override = ExamClearanceOverride::query()->findOrFail($id);
        $student = Student::query()->with('program')->findOrFail($override->student_id);
        $this->assertMajorProgramInScope($user, $this->majorProgramOf($student));
        $semester = Semester::query()->with('academicSession')->findOrFail($override->semester_id);

        $override->forceFill(['deleted_by' => $user->id])->save();
        $override->delete();

        $this->audit->log(['userId' => $user->id, 'action' => 'DELETE', 'entityType' => 'ExamClearanceOverride', 'entityId' => $override->id,
            'oldValues' => ['student_id' => $student->id, 'semester_id' => $semester->id, 'reason' => $override->reason]]);
        $this->dispatcher->afterOverrideChanged($student->id, $semester->id);

        return response()->json(['data' => $this->clearance->forStudent($student, $semester)]);
    }

    /** POST /exam-clearance/lms-sync — 202, the Moodle work runs after the response. */
    public function startLmsSync(ExamClearanceLmsSyncRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.sync');
        $semester = Semester::query()->with('academicSession')->findOrFail((int) $request->integer('semester_id'));
        $majorProgramId = $request->filled('major_program_id') ? (int) $request->integer('major_program_id') : $this->sessionMajorProgram($semester);
        $this->assertMajorProgramInScope($user, $majorProgramId);
        $this->assertWholeSemesterAllowed($user, $majorProgramId);

        if (! $this->dispatcher->lockEnabledFor($majorProgramId)) {
            throw ProgressionException::make('LMS_LOCK_DISABLED', 'The Moodle exam lock is turned off in this major program\'s promotion policy (exam_lms_lock_enabled).');
        }

        $offerings = $this->lmsSync->offeringsInScope($semester, $majorProgramId)->count();

        $this->audit->log(['userId' => $user->id, 'action' => 'SYNC', 'entityType' => 'ExamClearanceLmsSync', 'entityId' => $semester->id,
            'newValues' => ['semester_id' => $semester->id, 'major_program_id' => $majorProgramId, 'offerings' => $offerings]]);

        $semesterId = $semester->id;
        dispatch(static function () use ($semesterId, $majorProgramId) {
            try {
                app(ExamClearanceLmsSyncService::class)->syncSemester($semesterId, $majorProgramId);
            } catch (Throwable $e) {
                Log::warning('Exam clearance LMS sync (admin button) failed', ['semesterId' => $semesterId, 'majorProgramId' => $majorProgramId, 'error' => $e->getMessage()]);
            }
        })->afterResponse();

        return response()->json(['data' => ['queued' => true, 'offerings' => $offerings]], Response::HTTP_ACCEPTED);
    }

    /** GET /exam-clearance/lms-sync?semester_id=&major_program_id= */
    public function lmsStatus(Request $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.view');
        $request->validate([
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'major_program_id' => ['nullable', 'integer', 'exists:major_programs,id'],
        ]);
        $semester = Semester::query()->with('academicSession')->findOrFail((int) $request->integer('semester_id'));
        $majorProgramId = $request->filled('major_program_id') ? (int) $request->integer('major_program_id') : $this->sessionMajorProgram($semester);
        $this->assertMajorProgramInScope($user, $majorProgramId);
        $this->assertWholeSemesterAllowed($user, $majorProgramId);

        $offerings = $this->lmsSync->offeringsInScope($semester, $majorProgramId);
        $groups = ExamClearanceLmsGroup::query()->whereIn('course_offering_id', $offerings->pluck('id'))->get()->keyBy('course_offering_id');
        $moodleCourses = \App\Models\MoodleSync\MoodleSyncCourse::query()->whereIn('course_offering_id', $offerings->pluck('id'))->pluck('moodle_course_id', 'course_offering_id');

        return response()->json(['data' => [
            'enabled' => $this->dispatcher->lockEnabledFor($majorProgramId),
            'offerings' => $offerings->map(function ($offering) use ($groups, $moodleCourses) {
                $group = $groups->get($offering->id);

                return [
                    'offering_id' => $offering->id,
                    'course_code' => $offering->course?->code,
                    'moodle_course_id' => $group?->moodle_course_id ?? $moodleCourses->get($offering->id),
                    'status' => $group?->status ?? 'PENDING',
                    'member_count' => (int) ($group?->member_count ?? 0),
                    'error' => $group?->error,
                    'last_synced_at' => optional($group?->last_synced_at)?->toISOString(),
                ];
            })->values()->all(),
        ]]);
    }

    /** @return array{0: Semester, 1: array<string, mixed>} */
    private function listFilters(ListExamClearanceRequest $request, User $user): array
    {
        $majorProgramId = $request->filled('major_program_id') ? (int) $request->integer('major_program_id') : null;
        $this->assertMajorProgramInScope($user, $majorProgramId);

        if ($request->filled('semester_id')) {
            $semester = Semester::query()->with('academicSession')->findOrFail((int) $request->integer('semester_id'));
        } else {
            $session = AcademicSession::activeFor($majorProgramId);
            $semester = $session !== null ? Semester::query()->with('academicSession')->where('academic_session_id', $session->id)->where('is_active', true)->first() : null;
            abort_if($semester === null, Response::HTTP_NOT_FOUND, 'No active semester found for this major program — pass semester_id.');
        }

        // Scoped callers without an explicit major program see only theirs.
        $scope = $user->majorProgramScope();
        $majorProgramIds = $majorProgramId !== null ? [$majorProgramId] : ($scope === 'ALL' ? null : collect($scope)->pluck('id')->map(fn ($id) => (int) $id)->all());

        return [$semester, [
            'major_program_ids' => $majorProgramIds,
            'course_offering_id' => $request->filled('course_offering_id') ? (int) $request->integer('course_offering_id') : null,
            'search' => $request->filled('search') ? (string) $request->string('search') : null,
            'status' => $request->filled('status') ? (string) $request->string('status') : null,
        ]];
    }

    private function semesterFor(Request $request, Student $student): Semester
    {
        if ($request->filled('semester_id')) {
            $semester = Semester::query()->with('academicSession')->find((int) $request->integer('semester_id'));
            abort_if($semester === null, Response::HTTP_NOT_FOUND, 'Semester not found.');

            return $semester;
        }

        $semester = $this->clearance->activeSemesterFor($student);
        abort_if($semester === null, Response::HTTP_NOT_FOUND, 'No active semester found for this student\'s program — pass semester_id.');

        return $semester->loadMissing('academicSession');
    }

    private function majorProgramOf(Student $student): ?int
    {
        $student->loadMissing('program');

        return $student->program?->major_program_id !== null ? (int) $student->program->major_program_id : null;
    }

    private function sessionMajorProgram(Semester $semester): ?int
    {
        $id = $semester->academicSession?->major_program_id;

        return $id !== null ? (int) $id : null;
    }

    /** A scoped admin may not sync/inspect an institution-wide semester without naming their major program. */
    private function assertWholeSemesterAllowed(User $user, ?int $majorProgramId): void
    {
        abort_if($majorProgramId === null && $user->majorProgramScope() !== 'ALL', Response::HTTP_FORBIDDEN, 'OUT_OF_SCOPE: pass major_program_id for a semester shared by several major programs.');
    }
}
