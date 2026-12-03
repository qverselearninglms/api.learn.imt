<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncCohort;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\PushCohortRequest;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Program Platform §C — /moodle-sync/cohorts. A cohort is
 * Program+AcademicSession(+Level); membership is normally driven
 * automatically off the StudentEnrollment lifecycle (see
 * EnrollmentService::enroll()/drop() -> MoodleSyncService::
 * syncCohortMembership()) — push/sync-members here are the
 * admin-triggered create + drift-reconciliation actions.
 *
 * Response envelope: every action here is wrapped in {data: ...}, matching
 * this controller's own sibling CategorySyncController::push() exactly
 * (confirmed by reading it, not assumed from the frontend's design doc,
 * which claimed push/pull actions in this module are unwrapped — that
 * doesn't match the real, already-shipped code).
 */
class CohortSyncController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $rows = $this->sync->listCohortsWithMemberCount();

        return response()->json(['data' => $rows->map(fn(array $row) => $this->serialize($row['cohort'], $row['memberCount']))->values()->all()]);
    }

    public function push(PushCohortRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushCohort(
            $request->validated('programId'),
            $request->validated('academicSessionId'),
            $request->validated('levelId'),
            $admin,
        );

        return response()->json(['data' => $this->serialize($mapping, null)], Response::HTTP_CREATED);
    }

    public function syncMembers(Request $request, MoodleSyncCohort $cohort): JsonResponse
    {
        $this->requireAdmin($request);
        $result = $this->sync->syncCohortMembers($cohort);

        return response()->json(['data' => $result]);
    }

    private function serialize(MoodleSyncCohort $c, ?int $memberCount): array
    {
        $c->loadMissing(['program', 'academicSession', 'level']);

        return [
            'id' => $c->id,
            'programId' => $c->program_id,
            'programName' => $c->program?->name,
            'academicSessionId' => $c->academic_session_id,
            'academicSessionName' => $c->academicSession?->name,
            'levelId' => $c->level_id,
            'levelName' => $c->level?->name,
            'moodleCohortId' => $c->moodle_cohort_id,
            'name' => $c->name,
            'syncStatus' => $c->sync_status,
            'syncError' => $c->sync_error,
            'lastSyncAt' => optional($c->last_sync_at)?->toISOString(),
            'memberCount' => $memberCount,
        ];
    }
}
