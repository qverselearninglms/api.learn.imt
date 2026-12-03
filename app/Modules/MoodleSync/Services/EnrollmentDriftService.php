<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleEnrollmentDrift;
use App\Models\MoodleSync\MoodleEnrollmentDriftScan;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * ENROLLMENT_DRIFT.md — the portal is the authority on enrollments (unlike
 * Reconcile, which trusts Moodle); this only ever reports drift and applies
 * an admin's explicit, reasoned fix. It never creates a portal enrollment
 * and never touches the portal on MISSING_IN_MOODLE (only re-pushes what
 * the portal already believes) or ONLY_IN_MOODLE (only removes the Moodle
 * side, on request).
 */
class EnrollmentDriftService
{
    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly MoodleSyncService $sync,
        private readonly AuditService $audit,
    ) {
    }

    // ------------------------------------------------------------------
    // Check (per course, synchronous)
    // ------------------------------------------------------------------

    public function checkCourse(int $moodleCourseId, User $admin): array
    {
        // One Moodle course serves every session (2026-11-25): compare it with
        // the registrations of every session's offering linked to it.
        $syncCourse = MoodleSyncCourse::currentFor($moodleCourseId);
        abort_if($syncCourse === null, Response::HTTP_NOT_FOUND, 'COURSE_NOT_SYNCED');

        $studentRoleId = app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class)->student();

        $live = collect($this->api->getEnrolledUsers($moodleCourseId));
        $liveStudents = $live->filter(
            fn (array $u) => collect($u['roles'] ?? [])->contains(fn (array $r) => (int) ($r['roleid'] ?? 0) === $studentRoleId)
        )->keyBy(fn (array $u) => (int) $u['id']);

        $portalEnrollments = StudentEnrollment::query()
            ->whereIn('offering_id', MoodleSyncCourse::offeringIdsFor($moodleCourseId))
            ->where('status', 'ENROLLED')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'HISTORY'))
            ->with(['moodleSyncEnrollment.syncUser', 'student.user'])
            ->get();

        $syncedPortalByMoodleUserId = [];
        $failedPush = 0;
        $pendingPush = 0;

        foreach ($portalEnrollments as $enrollment) {
            $mapping = $enrollment->moodleSyncEnrollment;

            if ($mapping === null || $mapping->sync_status === 'PENDING') {
                $pendingPush++;
                continue;
            }
            if ($mapping->sync_status === 'FAILED') {
                $failedPush++;
                continue;
            }
            if ($mapping->sync_status === 'SYNCED' && $mapping->syncUser !== null) {
                $syncedPortalByMoodleUserId[(int) $mapping->syncUser->moodle_user_id] = $enrollment;
            }
        }

        $now = now();
        $openConditionKeys = [];

        // MISSING_IN_MOODLE — a SYNCED portal enrollment absent from Moodle's live student list.
        foreach ($syncedPortalByMoodleUserId as $moodleUserId => $enrollment) {
            if ($liveStudents->has($moodleUserId)) {
                continue;
            }
            $user = $enrollment->student->user;
            $openConditionKeys[] = $this->upsertDrift(
                kind: 'MISSING_IN_MOODLE',
                moodleCourseId: $moodleCourseId,
                courseOfferingId: $enrollment->offering_id,
                studentEnrollmentId: $enrollment->id,
                portalUserId: $user?->id,
                moodleUserId: null,
                snapshot: [
                    'studentName' => $user !== null ? trim("{$user->first_name} {$user->last_name}") : null,
                    'matricNumber' => $enrollment->student->matric_number ?? null,
                    'email' => $user?->email,
                ],
                now: $now,
            );
        }

        // ONLY_IN_MOODLE — a live Moodle student enrollment with no matching SYNCED portal enrollment.
        foreach ($liveStudents as $moodleUserId => $liveUser) {
            if (array_key_exists($moodleUserId, $syncedPortalByMoodleUserId)) {
                continue;
            }
            $portalUser = MoodleSyncUser::query()->where('moodle_user_id', $moodleUserId)->first()?->user;
            $openConditionKeys[] = $this->upsertDrift(
                kind: 'ONLY_IN_MOODLE',
                moodleCourseId: $moodleCourseId,
                courseOfferingId: $syncCourse->course_offering_id,
                studentEnrollmentId: null,
                portalUserId: $portalUser?->id,
                moodleUserId: $moodleUserId,
                snapshot: [
                    'studentName' => $liveUser['fullname'] ?? null,
                    'matricNumber' => null,
                    'email' => $liveUser['email'] ?? null,
                ],
                now: $now,
            );
        }

        $cleared = $this->autoClear($moodleCourseId, $openConditionKeys, $now);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => 0, 'newValues' => [
            'direction' => 'DRIFT_CHECK', 'moodleCourseId' => $moodleCourseId,
            'missingInMoodle' => count(array_filter($openConditionKeys, fn ($k) => str_starts_with($k, 'MISSING_IN_MOODLE'))),
            'onlyInMoodle' => count(array_filter($openConditionKeys, fn ($k) => str_starts_with($k, 'ONLY_IN_MOODLE'))),
            'autoCleared' => $cleared,
        ]]);

        $items = MoodleEnrollmentDrift::query()
            ->where('moodle_course_id', $moodleCourseId)
            ->where('status', 'OPEN')
            ->orderByDesc('id')
            ->get();

        return [
            'moodleCourseId' => $moodleCourseId,
            'courseOfferingId' => $syncCourse->course_offering_id,
            'courseCode' => $syncCourse->courseOffering?->course?->code,
            'courseTitle' => $syncCourse->courseOffering?->course?->title,
            'checkedAt' => $now->toISOString(),
            'summary' => [
                'inSync' => count($syncedPortalByMoodleUserId) - count(array_filter($openConditionKeys, fn ($k) => str_starts_with($k, 'MISSING_IN_MOODLE'))),
                'missingInMoodle' => count(array_filter($openConditionKeys, fn ($k) => str_starts_with($k, 'MISSING_IN_MOODLE'))),
                'onlyInMoodle' => count(array_filter($openConditionKeys, fn ($k) => str_starts_with($k, 'ONLY_IN_MOODLE'))),
                'failedPush' => $failedPush,
                'pendingPush' => $pendingPush,
            ],
            'items' => $items->map(fn (MoodleEnrollmentDrift $d) => $this->serialize($d))->values()->all(),
        ];
    }

    /** @param array<string, mixed> $snapshot @return string the condition key, for auto-clear comparison */
    private function upsertDrift(string $kind, int $moodleCourseId, ?int $courseOfferingId, ?int $studentEnrollmentId, ?int $portalUserId, ?int $moodleUserId, array $snapshot, \Illuminate\Support\Carbon $now): string
    {
        $conditionKey = "{$kind}:{$moodleCourseId}:" . ($studentEnrollmentId ?? 0) . ':' . ($moodleUserId ?? 0);

        $existing = MoodleEnrollmentDrift::query()
            ->where('moodle_course_id', $moodleCourseId)
            ->where('kind', $kind)
            ->where('student_enrollment_id', $studentEnrollmentId)
            ->where('moodle_user_id', $moodleUserId)
            ->whereIn('status', ['OPEN', 'DISMISSED'])
            ->first();

        if ($existing !== null) {
            // Dismiss suppresses re-flagging — README §3 rule — so only touch
            // last_seen_at, never resurrect an OPEN status on a DISMISSED row.
            $existing->update(['last_seen_at' => $now, 'snapshot' => $snapshot]);

            return $conditionKey;
        }

        MoodleEnrollmentDrift::query()->create([
            'kind' => $kind,
            'status' => 'OPEN',
            'moodle_course_id' => $moodleCourseId,
            'course_offering_id' => $courseOfferingId,
            'student_enrollment_id' => $studentEnrollmentId,
            'portal_user_id' => $portalUserId,
            'moodle_user_id' => $moodleUserId,
            'snapshot' => $snapshot,
            'detected_at' => $now,
            'last_seen_at' => $now,
        ]);

        return $conditionKey;
    }

    /** README §3 "Auto-clear" — any OPEN/DISMISSED item whose condition no longer holds becomes RESOLVED/AUTO_CLEARED. */
    private function autoClear(int $moodleCourseId, array $stillOpenConditionKeys, \Illuminate\Support\Carbon $now): int
    {
        $candidates = MoodleEnrollmentDrift::query()
            ->where('moodle_course_id', $moodleCourseId)
            ->whereIn('status', ['OPEN', 'DISMISSED'])
            ->get();

        $cleared = 0;
        foreach ($candidates as $item) {
            $key = "{$item->kind}:{$item->moodle_course_id}:" . ($item->student_enrollment_id ?? 0) . ':' . ($item->moodle_user_id ?? 0);
            if (in_array($key, $stillOpenConditionKeys, true)) {
                continue;
            }
            $item->update(['status' => 'RESOLVED', 'resolution' => 'AUTO_CLEARED', 'resolved_at' => $now]);
            $cleared++;
        }

        return $cleared;
    }

    // ------------------------------------------------------------------
    // Scan (every synced course; runs after the HTTP response is sent —
    // this app has no real queue, QUEUE_CONNECTION=sync, so a true
    // synchronous loop over hundreds of Moodle calls would hold the
    // request open for minutes. dispatch(...)->afterResponse() defers the
    // closure until after the 202 is flushed to the client, in the same
    // PHP-FPM worker — no new infrastructure, and the 202/poll contract
    // still holds as long as the server supports flushing early (cPanel's
    // Apache+mod_php setup may not — worst case the client just waits
    // longer for the same 202, rather than the contract breaking).
    // ------------------------------------------------------------------

    public function startScan(User $admin): array
    {
        $running = MoodleEnrollmentDriftScan::query()->where('status', 'RUNNING')->first();
        abort_if($running !== null, Response::HTTP_CONFLICT, 'SCAN_IN_PROGRESS');

        $courseIds = MoodleSyncCourse::query()->where('sync_status', 'SYNCED')->pluck('moodle_course_id');

        $scan = MoodleEnrollmentDriftScan::query()->create([
            'status' => 'RUNNING',
            'courses_total' => $courseIds->count(),
            'courses_checked' => 0,
            'started_by' => $admin->id,
            'started_at' => now(),
        ]);

        $scanId = $scan->id;
        $adminId = $admin->id;

        dispatch(function () use ($scanId, $courseIds, $adminId) {
            $this->runScan($scanId, $courseIds, $adminId);
        })->afterResponse();

        Log::info('Enrollment drift scan started', ['scanId' => $scanId, 'coursesTotal' => $courseIds->count(), 'adminId' => $adminId]);

        return $this->serializeScan($scan);
    }

    private function runScan(int $scanId, Collection $courseIds, int $adminId): void
    {
        $scan = MoodleEnrollmentDriftScan::query()->find($scanId);
        if ($scan === null) {
            return;
        }
        $admin = User::query()->find($adminId);
        if ($admin === null) {
            $scan->update(['status' => 'FAILED', 'finished_at' => now(), 'error' => 'Started-by user no longer exists.']);

            return;
        }

        try {
            foreach ($courseIds as $moodleCourseId) {
                try {
                    $this->checkCourse((int) $moodleCourseId, $admin);
                } catch (Throwable $e) {
                    Log::warning('Enrollment drift scan: course check failed', ['moodleCourseId' => $moodleCourseId, 'error' => $e->getMessage()]);
                }
                $scan->increment('courses_checked');
            }
            $scan->update(['status' => 'COMPLETED', 'finished_at' => now()]);
            Log::info('Enrollment drift scan completed', ['scanId' => $scanId, 'coursesChecked' => $scan->courses_checked]);
        } catch (Throwable $e) {
            $scan->update(['status' => 'FAILED', 'finished_at' => now(), 'error' => $e->getMessage()]);
            Log::error('Enrollment drift scan failed', ['scanId' => $scanId, 'error' => $e->getMessage()]);
        }
    }

    public function scanStatus(): array
    {
        $scan = MoodleEnrollmentDriftScan::query()->orderByDesc('id')->first();

        if ($scan === null) {
            return ['status' => 'IDLE', 'coursesTotal' => null, 'coursesChecked' => null, 'startedAt' => null, 'finishedAt' => null, 'error' => null];
        }

        return $this->serializeScan($scan);
    }

    private function serializeScan(MoodleEnrollmentDriftScan $scan): array
    {
        return [
            'status' => $scan->status,
            'coursesTotal' => $scan->courses_total,
            'coursesChecked' => $scan->courses_checked,
            'startedAt' => $scan->started_at?->toISOString(),
            'finishedAt' => $scan->finished_at?->toISOString(),
            'error' => $scan->error,
        ];
    }

    // ------------------------------------------------------------------
    // Report
    // ------------------------------------------------------------------

    public function list(array $filters): LengthAwarePaginator
    {
        $query = MoodleEnrollmentDrift::query()->with('courseOffering.course');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['kind'])) {
            $query->where('kind', $filters['kind']);
        }
        if (! empty($filters['moodleCourseId'])) {
            $query->where('moodle_course_id', $filters['moodleCourseId']);
        }

        $limit = min((int) ($filters['limit'] ?? 25), 100);

        return $query->orderByDesc('id')->paginate($limit, page: (int) ($filters['page'] ?? 1));
    }

    public function summary(): array
    {
        $open = MoodleEnrollmentDrift::query()->where('status', 'OPEN')
            ->selectRaw("kind, count(*) as c")->groupBy('kind')->pluck('c', 'kind');

        $dismissed = MoodleEnrollmentDrift::query()->where('status', 'DISMISSED')->count();

        $lastScan = MoodleEnrollmentDriftScan::query()->orderByDesc('id')->first();

        return [
            'open' => [
                'missingInMoodle' => (int) ($open['MISSING_IN_MOODLE'] ?? 0),
                'onlyInMoodle' => (int) ($open['ONLY_IN_MOODLE'] ?? 0),
            ],
            'dismissed' => $dismissed,
            'lastScanAt' => $lastScan?->started_at?->toISOString(),
            'lastScanStatus' => $lastScan?->status,
        ];
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    public function reEnroll(int $id, User $admin): MoodleEnrollmentDrift
    {
        $item = $this->findOpen($id, 'MISSING_IN_MOODLE');

        $mapping = $this->sync->pushEnrollment($item->student_enrollment_id, $admin);
        abort_if($mapping->sync_status !== 'SYNCED', Response::HTTP_BAD_GATEWAY, 'MOODLE_ERROR: ' . ($mapping->sync_error ?? 'Moodle push failed.'));

        $item->update(['status' => 'RESOLVED', 'resolution' => 'RE_ENROLLED', 'resolved_at' => now(), 'resolved_by' => $admin->id]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => $item->id, 'newValues' => ['direction' => 'DRIFT_RE_ENROLL']]);

        return $item->refresh();
    }

    public function unenrol(int $id, string $reason, User $admin): MoodleEnrollmentDrift
    {
        $item = $this->findOpen($id, 'ONLY_IN_MOODLE');

        try {
            $this->api->unenrolUsers([['userid' => $item->moodle_user_id, 'courseid' => $item->moodle_course_id]]);
        } catch (Throwable $e) {
            $message = $e->getMessage();
            // Best-effort classification — Moodle's manual-unenrol call only
            // touches manual enrolments; a student enrolled via cohort sync,
            // self-enrolment, etc. produces an error naming the other
            // method/plugin rather than succeeding silently.
            if (preg_match('/(cohort|self|enrolinstance|not.?enrol|method)/i', $message)) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'UNENROL_METHOD_UNSUPPORTED: ' . $message);
            }
            abort(Response::HTTP_BAD_GATEWAY, 'MOODLE_ERROR: ' . $message);
        }

        $item->update(['status' => 'RESOLVED', 'resolution' => 'UNENROLLED_IN_MOODLE', 'resolution_note' => $reason, 'resolved_at' => now(), 'resolved_by' => $admin->id]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => $item->id, 'newValues' => ['direction' => 'DRIFT_UNENROL', 'reason' => $reason]]);

        return $item->refresh();
    }

    public function dismiss(int $id, string $reason, User $admin): MoodleEnrollmentDrift
    {
        $item = MoodleEnrollmentDrift::query()->findOrFail($id);
        abort_if($item->status !== 'OPEN', Response::HTTP_CONFLICT, 'DRIFT_NOT_OPEN');

        $item->update(['status' => 'DISMISSED', 'resolution' => 'DISMISSED', 'resolution_note' => $reason, 'resolved_at' => now(), 'resolved_by' => $admin->id]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => $item->id, 'newValues' => ['direction' => 'DRIFT_DISMISS', 'reason' => $reason]]);

        return $item->refresh();
    }

    public function reopen(int $id, User $admin): MoodleEnrollmentDrift
    {
        $item = MoodleEnrollmentDrift::query()->findOrFail($id);
        abort_if($item->status !== 'DISMISSED', Response::HTTP_CONFLICT, 'DRIFT_NOT_DISMISSED');

        $item->update(['status' => 'OPEN', 'resolution' => null, 'resolution_note' => null, 'resolved_at' => null, 'resolved_by' => null]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleEnrollmentDrift', 'entityId' => $item->id, 'newValues' => ['direction' => 'DRIFT_REOPEN']]);

        return $item->refresh();
    }

    private function findOpen(int $id, string $expectedKind): MoodleEnrollmentDrift
    {
        $item = MoodleEnrollmentDrift::query()->findOrFail($id);
        abort_if($item->status !== 'OPEN', Response::HTTP_CONFLICT, 'DRIFT_NOT_OPEN');
        abort_if($item->kind !== $expectedKind, Response::HTTP_UNPROCESSABLE_ENTITY, 'WRONG_DRIFT_KIND');

        return $item;
    }

    public function serialize(MoodleEnrollmentDrift $d): array
    {
        $course = $d->relationLoaded('courseOffering') ? $d->courseOffering?->course : $d->courseOffering()->with('course')->first()?->course;
        $snapshot = $d->snapshot ?? [];

        return [
            'id' => $d->id,
            'kind' => $d->kind,
            'status' => $d->status,
            'moodleCourseId' => $d->moodle_course_id,
            'courseOfferingId' => $d->course_offering_id,
            'courseCode' => $course?->code,
            'courseTitle' => $course?->title,
            'studentEnrollmentId' => $d->student_enrollment_id,
            'portalUserId' => $d->portal_user_id,
            'moodleUserId' => $d->moodle_user_id,
            'studentName' => $snapshot['studentName'] ?? null,
            'matricNumber' => $snapshot['matricNumber'] ?? null,
            'email' => $snapshot['email'] ?? null,
            'detectedAt' => $d->detected_at?->toISOString(),
            'lastSeenAt' => $d->last_seen_at?->toISOString(),
            'resolvedAt' => $d->resolved_at?->toISOString(),
            'resolvedBy' => $d->resolved_by,
            'resolution' => $d->resolution,
            'resolutionNote' => $d->resolution_note,
        ];
    }
}
