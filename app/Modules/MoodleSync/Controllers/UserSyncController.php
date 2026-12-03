<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\PushBulkUsersRequest;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserSyncController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleSyncService $sync)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = MoodleSyncUser::query()->with('user.lecturer', 'user.staff', 'user.student');
        if ($request->filled('role')) {
            $query->where('moodle_role', $request->string('role'));
        }
        if ($request->filled('status')) {
            $query->where('sync_status', $request->string('status'));
        }

        return response()->json(['data' => $query->orderByDesc('id')->get()->map(fn(MoodleSyncUser $u) => $this->serialize($u))->values()->all()]);
    }

    public function show(Request $request, MoodleSyncUser $user): JsonResponse
    {
        $this->requireAdmin($request);
        $user->loadMissing('user.lecturer', 'user.staff', 'user.student');

        return response()->json(['data' => $this->serialize($user)]);
    }

    public function byUser(Request $request, int $userId): JsonResponse
    {
        $this->requireAdmin($request);
        $mapping = MoodleSyncUser::query()->with('user.lecturer', 'user.staff', 'user.student')->where('user_id', $userId)->firstOrFail();

        return response()->json(['data' => $this->serialize($mapping)]);
    }

    public function push(Request $request, int $userId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushUser($userId, $admin);

        return response()->json($this->serialize($mapping), Response::HTTP_CREATED);
    }

    public function pushBulk(PushBulkUsersRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $result = $this->sync->pushBulkUsers($request->validated('userIds'), $admin);

        return response()->json(['data' => [
            'pushed' => collect($result['pushed'])->map(fn(MoodleSyncUser $u) => $this->serialize($u))->values()->all(),
            'errors' => $result['errors'],
        ]], Response::HTTP_CREATED);
    }

    public function pull(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullUsers($admin)], Response::HTTP_CREATED);
    }

    /** GET /moodle-sync/users/unmatched — real people with a valid Moodle role but no portal account yet. */
    public function unmatched(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->previewUnmatchedUsers()]);
    }

    /**
     * POST /moodle-sync/users/create-tutors {moodleUserIds?: int[]} — portal
     * tutor accounts for Moodle editingteachers who have none (all of them
     * when no ids are given).
     */
    public function createTutors(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $data = $request->validate(['moodleUserIds' => ['sometimes', 'array'], 'moodleUserIds.*' => ['integer']]);

        return response()->json(['data' => $this->sync->createTutorsFromMoodle(isset($data['moodleUserIds']) ? array_map('intval', $data['moodleUserIds']) : null, $admin)], Response::HTTP_CREATED);
    }

    /**
     * POST /moodle-sync/users/actions — apply (or, with apply=false, preview)
     * the Action column of an uploaded skipped/unmatched sheet.
     */
    public function actions(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            'rows' => ['required', 'array', 'min:1', 'max:5000'],
            'rows.*.moodleUserId' => ['required', 'integer'],
            'rows.*.action' => ['nullable', 'string', 'max:40'],
            'rows.*.portalEmail' => ['nullable', 'string', 'max:255'],
            'rows.*.programme' => ['nullable', 'string', 'max:200'],
            'rows.*.level' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json(['data' => $this->sync->applyUserActions($data['rows'], (bool) $data['apply'], $admin)]);
    }

    public function pullOne(Request $request, int $moodleUserId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullUser($moodleUserId, $admin)], Response::HTTP_CREATED);
    }

    /**
     * DELETE /moodle-sync/users/:id — Moodle Sync Reconcile & Reset
     * API_CONTRACTS.md §1 "for parity" with the existing category dismiss
     * endpoint. Deletes the MAPPING row only — never the portal User.
     * Only allowed once reconcile has flagged the row REMOVED_IN_MOODLE.
     */
    public function destroy(Request $request, MoodleSyncUser $user): JsonResponse
    {
        $this->requireAdmin($request);
        abort_if($user->sync_status !== 'REMOVED_IN_MOODLE', Response::HTTP_CONFLICT, 'MAPPING_STILL_ACTIVE');

        $user->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(MoodleSyncUser $u): array
    {
        $portalUser = $u->relationLoaded('user') ? $u->user : null;

        return [
            'id' => $u->id,
            'userId' => $u->user_id,
            'name' => $portalUser !== null ? trim("{$portalUser->first_name} {$portalUser->last_name}") : null,
            'email' => $portalUser?->email,
            'portalRole' => $this->derivePortalRole($portalUser),
            'moodleUserId' => $u->moodle_user_id,
            'moodleUsername' => $u->moodle_username,
            'moodleRole' => $u->moodle_role,
            'syncStatus' => $u->sync_status,
            'syncDirection' => $u->sync_direction,
            'lastSyncAt' => optional($u->last_sync_at)?->toISOString(),
            'syncError' => $u->sync_error,
        ];
    }

    /**
     * moodle_sync doc's "Frontend Contract Additions" — portalRole should
     * be one of STUDENT|TUTOR|STAFF|ADMIN. Reuses the exact same
     * sub-profile bucketing MoodleSyncService::pushUser() already uses to
     * decide the Moodle role (lecturer→editingteacher, staff→manager,
     * student→student, default→manager) instead of a second lookup
     * against the unrelated `roles` table — the doc's own hint that "no
     * new lookup should be needed".
     */
    private function derivePortalRole(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return match (true) {
            $user->lecturer !== null => 'TUTOR',
            $user->staff !== null => 'STAFF',
            $user->student !== null => 'STUDENT',
            default => 'ADMIN',
        };
    }
}
