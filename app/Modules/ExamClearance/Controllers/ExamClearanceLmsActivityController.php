<?php

namespace App\Modules\ExamClearance\Controllers;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\ExamClearance\Requests\ListExamClearanceLmsActivitiesRequest;
use App\Modules\ExamClearance\Requests\RestrictAllExamClearanceLmsActivitiesRequest;
use App\Modules\ExamClearance\Requests\RestrictExamClearanceLmsActivitiesRequest;
use App\Modules\ExamClearance\Services\ExamClearanceLmsActivityService;
use App\Modules\ExamClearance\Services\ExamClearanceLmsSyncService;
use App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\Progression\Controllers\ProgressionBaseController;
use App\Modules\Progression\Exceptions\ProgressionException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * LMS exam activities — docs/two-phase-progression/API_CONTRACTS.md §7.
 * Checklist of each offering's Moodle quiz/assignment activities and their
 * "Exam cleared" Restrict access state; one-click restriction through the
 * local_qverseexamlock Moodle plugin when it is installed. Same permission
 * and major-program scoping as the §6 lms-sync endpoints.
 */
class ExamClearanceLmsActivityController extends ProgressionBaseController
{
    public function __construct(
        private readonly ExamClearanceLmsActivityService $activities,
        private readonly ExamClearanceLmsSyncService $lmsSync,
        private readonly ExamClearanceSyncDispatcher $dispatcher,
        private readonly AuditService $audit,
    ) {
    }

    /** GET /exam-clearance/lms-activities?semester_id=&major_program_id=&offering_id= */
    public function index(ListExamClearanceLmsActivitiesRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.view');
        [$semester, $majorProgramId] = $this->semesterScope($user, (int) $request->integer('semester_id'), $request->filled('major_program_id') ? (int) $request->integer('major_program_id') : null);

        $data = $this->activities->checklist($semester, $majorProgramId, $request->filled('offering_id') ? (int) $request->integer('offering_id') : null);

        return response()->json(['data' => ['lock_enabled' => $this->dispatcher->lockEnabledFor($majorProgramId)] + $data]);
    }

    /** POST /exam-clearance/lms-activities/restrict — { offering_id, cmids[1..100], restrict } */
    public function restrict(RestrictExamClearanceLmsActivitiesRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.sync');
        $data = $request->validated();
        $offering = CourseOffering::query()->with(['course:id,code,title', 'semester.academicSession'])->findOrFail((int) $data['offering_id']);
        $majorProgramId = $this->offeringMajorProgram($user, $offering);
        $this->assertCanChange($majorProgramId);

        $cmids = array_values(array_map('intval', $data['cmids']));
        $restrict = (bool) $data['restrict'];
        $results = $this->activities->restrict($offering, $cmids, $restrict);

        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'ExamClearanceLmsActivity', 'entityId' => $offering->id,
            'newValues' => ['offering_id' => $offering->id, 'restrict' => $restrict, 'cmids' => $cmids,
                'failed_cmids' => array_values(array_map(fn (array $r) => $r['cmid'], array_filter($results, fn (array $r) => ! $r['ok'])))]]);

        return response()->json(['data' => ['results' => $results]]);
    }

    /** POST /exam-clearance/lms-activities/restrict-all — { semester_id, major_program_id?, only_suggested = true } */
    public function restrictAll(RestrictAllExamClearanceLmsActivitiesRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.exam_clearance.sync');
        [$semester, $majorProgramId] = $this->semesterScope($user, (int) $request->integer('semester_id'), $request->filled('major_program_id') ? (int) $request->integer('major_program_id') : null);
        $this->assertCanChange($majorProgramId);

        $onlySuggested = $request->has('only_suggested') ? $request->boolean('only_suggested') : true;
        $result = $this->activities->restrictAll($semester, $majorProgramId, $onlySuggested);

        $failed = 0;
        foreach ($result['offerings'] as $o) {
            $failed += count(array_filter($o['results'], fn (array $r) => ! $r['ok']));
        }
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'ExamClearanceLmsActivity', 'entityId' => $semester->id,
            'newValues' => ['semester_id' => $semester->id, 'major_program_id' => $majorProgramId, 'only_suggested' => $onlySuggested, 'restrict' => true,
                'activities' => $result['total'], 'failed' => $failed,
                'offerings' => array_map(fn (array $o) => ['offering_id' => $o['offering_id'], 'cmids' => array_map(fn (array $r) => $r['cmid'], $o['results'])], $result['offerings'])]]);

        return response()->json(['data' => $result]);
    }

    /** @return array{0: Semester, 1: int|null} same defaulting/scoping as GET /exam-clearance/lms-sync */
    private function semesterScope(User $user, int $semesterId, ?int $majorProgramId): array
    {
        $semester = Semester::query()->with('academicSession')->findOrFail($semesterId);
        if ($majorProgramId === null && $semester->academicSession?->major_program_id !== null) {
            $majorProgramId = (int) $semester->academicSession->major_program_id;
        }
        $this->assertMajorProgramInScope($user, $majorProgramId);
        abort_if($majorProgramId === null && $user->majorProgramScope() !== 'ALL', Response::HTTP_FORBIDDEN, 'OUT_OF_SCOPE: pass major_program_id for a semester shared by several major programs.');

        return [$semester, $majorProgramId];
    }

    /**
     * The offering's session major program. For an institution-wide session,
     * a scoped admin reaches the offering only when it has an enrolled
     * student of one of their major programs (the lms-sync rule).
     */
    private function offeringMajorProgram(User $user, CourseOffering $offering): ?int
    {
        $sessionMp = $offering->semester?->academicSession?->major_program_id;
        if ($sessionMp !== null) {
            $this->assertMajorProgramInScope($user, (int) $sessionMp);

            return (int) $sessionMp;
        }

        $scope = $user->majorProgramScope();
        if ($scope === 'ALL') {
            return null;
        }
        foreach (collect($scope)->pluck('id')->map(fn ($id) => (int) $id) as $mpId) {
            if ($this->lmsSync->offeringsInScope($offering->semester, $mpId)->contains('id', $offering->id)) {
                return $mpId;
            }
        }
        abort(Response::HTTP_FORBIDDEN, 'OUT_OF_SCOPE: this record is not within your assigned scope.');
    }

    /** 422 LMS_LOCK_DISABLED (same rule as POST /exam-clearance/lms-sync), then 409 PLUGIN_NOT_INSTALLED. */
    private function assertCanChange(?int $majorProgramId): void
    {
        if (! $this->dispatcher->lockEnabledFor($majorProgramId)) {
            throw ProgressionException::make('LMS_LOCK_DISABLED', 'The Moodle exam lock is turned off in this major program\'s promotion policy (exam_lms_lock_enabled).');
        }
        if (! $this->activities->pluginAvailable()) {
            throw ProgressionException::make('PLUGIN_NOT_INSTALLED', 'The local_qverseexamlock Moodle plugin is not installed, or its function ' . MoodleApiClient::EXAM_LOCK_PLUGIN_FUNCTION . ' is not added to the LMS token\'s external service. Set Restrict access by hand using the checklist links.', [], Response::HTTP_CONFLICT);
        }
    }
}
