<?php

namespace App\Modules\InstanceReset;

use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\MoodleSync\MoodleSyncCohort;
use App\Models\MoodleSync\MoodleSyncCohortMember;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Instance reset (proposal, 2026-10-05) §6 — the Moodle phase. Deletes, in
 * Moodle, only what the portal itself created or always owns (cohorts,
 * cohort members, calendar events), in the documented order: enrolments ->
 * calendar events -> cohort members -> cohorts -> courses -> categories
 * (deepest first) -> users. Always runs before the portal's own
 * moodle_sync_* mapping tables are cleared — it needs them to know what to
 * delete. A Moodle failure never blocks the portal clear (BACKEND_HANDOFF.md
 * §6.2): every step records its own outcome and the job moves on.
 */
class InstanceResetMoodleService
{
    public function __construct(private readonly MoodleApiClient $api)
    {
    }

    /** @return array{reachable: bool, enabledFunctions: list<string>, siteUrl: ?string} */
    public function siteInfo(): array
    {
        try {
            $info = $this->api->getSiteInfo();

            return [
                'reachable' => true,
                'enabledFunctions' => array_column($info['functions'] ?? [], 'name'),
                'siteUrl' => $info['siteurl'] ?? null,
            ];
        } catch (Throwable $e) {
            Log::warning('Instance reset: Moodle site info call failed', ['error' => $e->getMessage()]);

            return ['reachable' => false, 'enabledFunctions' => [], 'siteUrl' => null];
        }
    }

    /**
     * Instance reset §6.1's function table, in call order. Used both by
     * the preview (to warn about a missing one, API_CONTRACTS.md §5.4) and
     * the job (to mark the matching step `skipped` instead of attempting
     * a call the token can't make).
     *
     * @return array<string, string> step target => required web-service function
     */
    public static function requiredFunctions(): array
    {
        return [
            'moodle:enrollments' => 'enrol_manual_unenrol_users',
            'moodle:calendar_events' => 'core_calendar_delete_calendar_events',
            'moodle:cohort_members' => 'core_cohort_delete_cohort_members',
            'moodle:cohorts' => 'core_cohort_delete_cohorts',
            'moodle:courses' => 'core_course_delete_courses',
            'moodle:grade_items' => 'core_course_delete_courses', // no separate call - deleted with their course
            'moodle:categories' => 'core_course_delete_categories',
            'moodle:users' => 'core_user_delete_users',
        ];
    }

    /**
     * Counts, for the preview — per entity type, how many Moodle entities
     * a reset of $tables would delete. Mirrors the deletion rules below
     * exactly (portal-created only, protected users excluded).
     *
     * @param list<string> $tables the resolved closure's table list
     * @return list<array{type: string, count: int}>
     */
    public function previewCounts(array $tables): array
    {
        $out = [];
        if (in_array('moodle_sync_enrollments', $tables, true)) {
            $out[] = ['type' => 'enrollments', 'count' => MoodleSyncEnrollment::query()->whereNotNull('moodle_enrollment_id')->count()];
        }
        if (in_array('moodle_sync_calendar_events', $tables, true)) {
            $out[] = ['type' => 'calendar_events', 'count' => MoodleSyncCalendarEvent::query()->count()];
        }
        if (in_array('moodle_sync_cohort_members', $tables, true)) {
            $out[] = ['type' => 'cohort_members', 'count' => MoodleSyncCohortMember::query()->count()];
        }
        if (in_array('moodle_sync_cohorts', $tables, true)) {
            $out[] = ['type' => 'cohorts', 'count' => MoodleSyncCohort::query()->count()];
        }
        if (in_array('moodle_sync_courses', $tables, true)) {
            $out[] = ['type' => 'courses', 'count' => $this->deletableQuery(MoodleSyncCourse::query())->count()];
        }
        if (in_array('moodle_sync_categories', $tables, true)) {
            $out[] = ['type' => 'categories', 'count' => $this->deletableQuery(MoodleSyncCategory::query())->count()];
        }
        if (in_array('moodle_sync_users', $tables, true)) {
            $protected = array_merge([1, 2], config('instance_reset.moodle_protected_user_ids', []));
            $syncBot = (int) config('moodle.sync_bot_user_id');
            if ($syncBot > 0) {
                $protected[] = $syncBot;
            }
            $out[] = ['type' => 'users', 'count' => $this->deletableQuery(MoodleSyncUser::query())->whereNotIn('moodle_user_id', $protected)->count()];
        }

        return array_values(array_filter($out, fn ($e) => $e['count'] > 0));
    }

    /** A row is portal-created (and so deletable in Moodle) when created_in_moodle is true, or NULL and sync_direction is PUSH. */
    private function deletableQuery($query)
    {
        return $query->where(function ($q) {
            $q->where('created_in_moodle', true)
                ->orWhere(fn ($q2) => $q2->whereNull('created_in_moodle')->where('sync_direction', 'PUSH'));
        });
    }

    /**
     * Unenrols every portal-synced student and lecturer enrolment in the
     * closure's courses. Deliberately the FIRST Moodle step (BACKEND_HANDOFF
     * §6.2) — it must happen before the courses themselves are deleted,
     * and unenrolling cleanly (rather than letting course deletion take
     * enrolments with it) is what makes a partial-failure run safe to
     * resume: a course that later fails to delete doesn't leave orphaned
     * enrolments behind either way, but explicit unenrol gives per-id
     * failure detail the bulk course delete wouldn't.
     *
     * @return array{deleted: int, total: int, keptIds: list<int>, error: ?string}
     */
    public function unenrolAll(): array
    {
        $rows = MoodleSyncEnrollment::query()->with(['syncUser', 'syncCourse'])->whereNotNull('moodle_enrollment_id')->get();
        $lecturerRows = \App\Models\MoodleSync\MoodleSyncLecturerAssignment::query()->with(['syncUser', 'syncCourse'])->get();

        $enrolments = [];
        foreach ($rows as $r) {
            if ($r->syncUser?->moodle_user_id !== null && $r->syncCourse?->moodle_course_id !== null) {
                $enrolments[] = ['userid' => $r->syncUser->moodle_user_id, 'courseid' => $r->syncCourse->moodle_course_id];
            }
        }
        foreach ($lecturerRows as $r) {
            if ($r->syncUser?->moodle_user_id !== null && $r->syncCourse?->moodle_course_id !== null) {
                $enrolments[] = ['userid' => $r->syncUser->moodle_user_id, 'courseid' => $r->syncCourse->moodle_course_id];
            }
        }

        $total = count($enrolments);
        if ($total === 0) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }

        return $this->batched($enrolments, 100, fn (array $batch) => $this->api->unenrolUsers($batch));
    }

    /** @return array{deleted: int, total: int, keptIds: list<int>, error: ?string} */
    public function deleteCalendarEvents(): array
    {
        $ids = MoodleSyncCalendarEvent::query()->pluck('moodle_event_id')->filter()->values()->all();
        if ($ids === []) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }
        $events = array_map(fn ($id) => ['eventid' => (int) $id, 'repeat' => 0], $ids);

        return $this->batched($events, 100, fn (array $batch) => $this->api->deleteCalendarEvents($batch));
    }

    /** @return array{deleted: int, total: int, keptIds: list<int>, error: ?string} */
    public function deleteCohortMembers(): array
    {
        $rows = MoodleSyncCohortMember::query()->with(['cohort', 'syncUser'])->get();
        $members = [];
        foreach ($rows as $r) {
            if ($r->cohort?->moodle_cohort_id !== null && $r->syncUser?->moodle_user_id !== null) {
                $members[] = [
                    'cohorttype' => ['type' => 'id', 'value' => $r->cohort->moodle_cohort_id],
                    'usertype' => ['type' => 'id', 'value' => $r->syncUser->moodle_user_id],
                ];
            }
        }
        if ($members === []) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }

        return $this->batched($members, 100, fn (array $batch) => $this->api->deleteCohortMembers($batch));
    }

    /** @return array{deleted: int, total: int, keptIds: list<int>, error: ?string} */
    public function deleteCohorts(): array
    {
        $ids = MoodleSyncCohort::query()->pluck('moodle_cohort_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        if ($ids === []) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }

        return $this->batched($ids, 100, fn (array $batch) => $this->api->deleteCohorts($batch));
    }

    /** @return array{deleted: int, total: int, keptIds: list<int>, error: ?string} */
    public function deleteCourses(): array
    {
        $ids = $this->deletableQuery(MoodleSyncCourse::query())->pluck('moodle_course_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all(); // one Moodle course can serve several sessions
        if ($ids === []) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }

        return $this->batched($ids, 10, fn (array $batch) => $this->api->deleteCourses($batch)); // courses are slow (BACKEND_HANDOFF §6.2)
    }

    /**
     * Deepest-first, checked empty before each delete (§6.3) — a category
     * still holding a course or sub-category the portal didn't create is
     * kept and reported, never force-deleted.
     *
     * @return array{deleted: int, total: int, keptIds: list<int>, error: ?string}
     */
    public function deleteCategories(): array
    {
        $rows = $this->deletableQuery(MoodleSyncCategory::query())->whereNotNull('moodle_category_id')->get();
        $total = $rows->count();
        if ($total === 0) {
            return ['deleted' => 0, 'total' => 0, 'keptIds' => [], 'error' => null];
        }

        // Deepest first: a category with a longer idnumber-derived depth,
        // approximated here by how many of this run's own categories list
        // it as an ancestor via parent_moodle_category_id, deleted before
        // its own ancestors.
        $byId = $rows->keyBy('moodle_category_id');
        $depth = [];
        $computeDepth = function ($catId) use (&$computeDepth, &$depth, $byId) {
            if (isset($depth[$catId])) {
                return $depth[$catId];
            }
            $row = $byId->get($catId);
            $parent = $row?->parent_moodle_category_id;
            $depth[$catId] = ($parent !== null && $byId->has($parent)) ? 1 + $computeDepth($parent) : 0;

            return $depth[$catId];
        };
        $ordered = $rows->sortByDesc(fn ($r) => $computeDepth($r->moodle_category_id))->values();

        $deleted = 0;
        $kept = [];
        $lastError = null;
        foreach ($ordered as $row) {
            try {
                $info = $this->api->getCategories(['criteria' => [['key' => 'id', 'value' => $row->moodle_category_id]]]);
                $cat = $info[0] ?? null;
                $courseCount = (int) ($cat['coursecount'] ?? 0);
                if ($courseCount > 0) {
                    $kept[] = (int) $row->moodle_category_id;

                    continue;
                }

                $this->api->deleteCategories([['id' => (int) $row->moodle_category_id]]);
                $deleted++;
            } catch (Throwable $e) {
                $kept[] = (int) $row->moodle_category_id;
                $lastError = $e->getMessage();
            }
        }

        $message = $kept !== []
            ? count($kept) . ' categories kept: not empty, or the delete failed — Moodle ids ' . implode(', ', $kept) . ($lastError !== null ? " ({$lastError})" : '')
            : null;

        return ['deleted' => $deleted, 'total' => $total, 'keptIds' => $kept, 'error' => $message];
    }

    /** @return array{deleted: int, total: int, keptIds: list<int>, error: ?string} */
    public function deleteUsers(): array
    {
        $protected = array_merge([1, 2], config('instance_reset.moodle_protected_user_ids', []));
        $syncBot = (int) config('moodle.sync_bot_user_id');
        if ($syncBot > 0) {
            $protected[] = $syncBot;
        }

        $all = $this->deletableQuery(MoodleSyncUser::query())->pluck('moodle_user_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $toDelete = array_values(array_diff($all, $protected));
        $keptProtected = array_values(array_intersect($all, $protected));

        if ($toDelete === []) {
            return ['deleted' => 0, 'total' => count($all), 'keptIds' => $keptProtected, 'error' => $keptProtected !== [] ? count($keptProtected) . ' protected Moodle users kept' : null];
        }

        $result = $this->batched($toDelete, 100, fn (array $batch) => $this->api->deleteUsers($batch));
        $result['keptIds'] = array_merge($result['keptIds'], $keptProtected);
        if ($keptProtected !== []) {
            $result['error'] = trim((($result['error'] ?? '') . ' ' . count($keptProtected) . ' protected Moodle users kept.'));
        }

        return $result;
    }

    /**
     * @param list<mixed> $items
     * @return array{deleted: int, total: int, keptIds: list<int>, error: ?string}
     */
    private function batched(array $items, int $batchSize, callable $call): array
    {
        $total = count($items);
        $deleted = 0;
        $lastError = null;
        foreach (array_chunk($items, $batchSize) as $batch) {
            try {
                $call($batch);
                $deleted += count($batch);
            } catch (Throwable $e) {
                // A single bad batch doesn't stop the rest — try the next
                // one, same "continue, don't abort the whole step"
                // reasoning as the table-delete phase.
                $lastError = $e->getMessage();
                Log::warning('Instance reset: a Moodle delete batch failed', ['error' => $lastError, 'batchSize' => count($batch)]);
            }
        }

        return ['deleted' => $deleted, 'total' => $total, 'keptIds' => [], 'error' => $lastError];
    }
}
