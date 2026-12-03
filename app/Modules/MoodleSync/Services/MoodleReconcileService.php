<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Academic\AcademicUnit;
use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncReconcilePreview;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Moodle Sync Reconcile & Reset — sandbox/moodle-sync-reconciliation/
 * (README.md/API_CONTRACTS.md/SCHEMA_CHANGES.md). Reconcile (preview+apply)
 * for the identity-mapping modules that other portal data links to
 * (categories, courses, users) — never deletes a linked portal entity, only
 * marks a mapping REMOVED_IN_MOODLE. Reset (delete + optional re-pull) for
 * the pull-only caches (assessments, calendar, Moodle grades) — nothing on
 * the portal links to these, so a full wipe is safe.
 */
class MoodleReconcileService
{
    private const RECONCILABLE_MODULES = ['categories', 'courses', 'users'];
    private const RESETTABLE_MODULES = ['assessments', 'calendar', 'grades'];
    private const PREVIEW_TTL_MINUTES = 15;

    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly MoodleDbReader $moodleDb,
        private readonly MoodleSyncService $sync,
        private readonly AuditService $audit,
    ) {
    }

    public static function isReconcilableModule(string $module): bool
    {
        return in_array($module, self::RECONCILABLE_MODULES, true);
    }

    public static function isResettableModule(string $module): bool
    {
        return in_array($module, self::RESETTABLE_MODULES, true);
    }

    // ------------------------------------------------------------------
    // Preview
    // ------------------------------------------------------------------

    /**
     * @param list<int>|null $scopeIds null = unrestricted (no narrowing); otherwise only changes whose item resolves to one of these major programs
     */
    public function preview(string $module, User $admin, ?array $scopeIds = null): array
    {
        [$changes, $hash] = match ($module) {
            'categories' => $this->diffCategories(),
            'courses' => $this->diffCourses(),
            'users' => $this->diffUsers(),
        };

        if ($scopeIds !== null) {
            $changes = $this->narrowToMajorPrograms($module, $changes, $scopeIds);
        }

        $summary = $this->summarize($changes);

        $preview = MoodleSyncReconcilePreview::query()->create([
            'module' => $module,
            'changes' => $changes,
            'moodle_hash' => $hash,
            'created_by' => $admin->id,
            'expires_at' => now()->addMinutes(self::PREVIEW_TTL_MINUTES),
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncReconcilePreview', 'entityId' => 0, 'newValues' => ['module' => $module, 'direction' => 'RECONCILE_PREVIEW', 'summary' => $summary]]);

        return [
            'previewId' => $preview->id,
            'module' => $module,
            'expiresAt' => $preview->expires_at->toISOString(),
            'summary' => $summary,
            'changes' => $changes,
        ];
    }

    /**
     * A36 — keeps only the changes that belong to the given major programs. An item whose major
     * program cannot be resolved (e.g. a brand-new Moodle category/course with no local mapping yet)
     * is only ever shown to unrestricted callers, never guessed into someone's scope.
     *
     * @param list<array<string, mixed>> $changes
     * @param list<int> $scopeIds
     * @return list<array<string, mixed>>
     */
    private function narrowToMajorPrograms(string $module, array $changes, array $scopeIds): array
    {
        $resolver = app(CategoryMajorProgramResolver::class);

        $courseMajor = $module === 'courses'
            ? MoodleSyncCourse::query()->with('courseOffering.academicSession')->get()->mapWithKeys(fn ($c) => [$c->id => $c->courseOffering?->academicSession?->major_program_id])
            : collect();

        $userMajors = collect();
        if ($module === 'users') {
            $userMajors = \App\Models\MoodleSync\MoodleSyncUser::query()->with(['user.student.program', 'user.userRoles'])->get()->mapWithKeys(function ($su) {
                $ids = $su->user?->userRoles?->pluck('major_program_id')->filter()->all() ?? [];
                if ($su->user?->student?->program?->major_program_id !== null) {
                    $ids[] = (int) $su->user->student->program->major_program_id;
                }

                return [$su->id => array_map('intval', $ids)];
            });
        }

        return array_values(array_filter($changes, function (array $c) use ($module, $scopeIds, $resolver, $courseMajor, $userMajors) {
            $ids = match ($module) {
                'categories' => [isset($c['moodleId']) ? $resolver->forMoodleCategoryId((int) $c['moodleId']) : null],
                'courses' => [isset($c['syncId']) ? ($courseMajor[$c['syncId']] ?? null) : null],
                default => $userMajors[$c['syncId'] ?? 0] ?? [],
            };

            return array_intersect(array_map('intval', array_filter($ids, fn ($i) => $i !== null)), $scopeIds) !== [];
        }));
    }

    // ------------------------------------------------------------------
    // Apply
    // ------------------------------------------------------------------

    public function apply(string $previewId, string $expectedModule, User $admin): array
    {
        $preview = MoodleSyncReconcilePreview::query()->find($previewId);
        // A previewId that belongs to a DIFFERENT module than the route
        // it's being applied through is treated identically to an unknown
        // id — API_CONTRACTS.md §1: "404 — unknown previewId, or previewId
        // belongs to a different module."
        abort_if($preview === null || $preview->module !== $expectedModule, Response::HTTP_NOT_FOUND, 'PREVIEW_NOT_FOUND');

        abort_if($preview->isApplied(), Response::HTTP_CONFLICT, 'PREVIEW_ALREADY_APPLIED');
        abort_if($preview->isExpired(), Response::HTTP_CONFLICT, 'PREVIEW_EXPIRED: This preview expired. Run a new preview.');

        [, $freshHash] = match ($preview->module) {
            'categories' => $this->diffCategories(),
            'courses' => $this->diffCourses(),
            'users' => $this->diffUsers(),
        };

        abort_if(
            $freshHash !== $preview->moodle_hash,
            Response::HTTP_CONFLICT,
            'PREVIEW_STALE: Moodle changed since this preview was generated. Run a new preview.'
        );

        $applied = DB::transaction(function () use ($preview) {
            return match ($preview->module) {
                'categories' => $this->applyCategoryChanges($preview->changes),
                'courses' => $this->applyCourseChanges($preview->changes),
                'users' => $this->applyUserChanges($preview->changes),
            };
        });

        $preview->update(['applied_at' => now()]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncReconcilePreview', 'entityId' => 0, 'newValues' => ['module' => $preview->module, 'direction' => 'RECONCILE_APPLY', 'applied' => $applied]]);
        Log::info('Moodle reconcile applied', ['module' => $preview->module, 'previewId' => $preview->id, 'applied' => $applied]);

        return ['module' => $preview->module, 'applied' => $applied];
    }

    // ------------------------------------------------------------------
    // Categories
    // ------------------------------------------------------------------

    /** @return array{0: list<array<string, mixed>>, 1: string} */
    private function diffCategories(): array
    {
        $liveCategories = collect($this->api->getCategories())->keyBy(fn($c) => (int) $c['id']);
        $liveNameById = $liveCategories->map(fn($c) => (string) $c['name']);

        $localRows = MoodleSyncCategory::query()->get()->keyBy('moodle_category_id');

        $changes = [];

        foreach ($liveCategories as $moodleId => $live) {
            $idnumber = (string) ($live['idnumber'] ?? '');
            $unitId = str_starts_with($idnumber, 'unit:') ? (int) substr($idnumber, 5) : null;
            $unit = $unitId !== null ? AcademicUnit::query()->find($unitId) : null;

            $liveParentName = ((int) ($live['parent'] ?? 0) !== 0) ? ($liveNameById->get((int) $live['parent']) ?? null) : null;

            if ($unit === null) {
                // No resolvable idnumber. Only a genuinely NEW needs-mapping
                // case is reported here — an already-flagged row stays
                // silently as-is (nothing new for the admin to review),
                // UNLESS it was marked REMOVED_IN_MOODLE and the category
                // (still unmapped) has reappeared — same B3g reasoning as
                // the resolvable-idnumber branch below, but this row can't
                // funnel through upsertCategoryMapping() (that needs a
                // resolvable unitId, which is exactly what's missing here),
                // so it's a direct, minimal field clear instead.
                $existingByMoodleId = $localRows->get($moodleId);
                if ($existingByMoodleId === null) {
                    $changes[] = [
                        'kind' => 'NEEDS_MAPPING',
                        'syncId' => null,
                        'moodleId' => $moodleId,
                        'name' => $live['name'],
                        'before' => null,
                        'after' => ['name' => $live['name'], 'parentName' => $liveParentName],
                    ];
                } elseif ($existingByMoodleId->sync_status === 'REMOVED_IN_MOODLE') {
                    $changes[] = [
                        'kind' => 'REAPPEARED_UNMAPPED',
                        'syncId' => $existingByMoodleId->id,
                        'moodleId' => $moodleId,
                        'name' => $live['name'],
                        'before' => null,
                        'after' => ['name' => $live['name'], 'parentName' => $liveParentName],
                    ];
                }
                continue;
            }

            $mapping = MoodleSyncCategory::query()->where('academic_unit_id', $unit->id)->first();

            if ($mapping === null) {
                $changes[] = [
                    'kind' => 'CREATE',
                    'syncId' => null,
                    'moodleId' => $moodleId,
                    'name' => $live['name'],
                    'before' => null,
                    'after' => ['name' => $live['name'], 'parentName' => $liveParentName],
                ];
                continue;
            }

            // B23 (found live 2026-09-28) — this live category's own
            // idnumber resolves to $unit, and a mapping row for $unit
            // exists, but that row's OWN moodle_category_id points at a
            // DIFFERENT Moodle category than this one — exactly the real
            // incident this was found from (a mapping row re-keyed to the
            // wrong portal node by a prior pull). Reported separately and
            // first, before the rename/move comparison below, which would
            // otherwise silently compare this live category against an
            // unrelated row's prior name/parent. Apply() refuses this
            // kind outright (see its own switch) — fixing it needs a
            // deliberate admin "Re-link" (POST .../resolve), not an
            // automatic reconcile write.
            if ($mapping->moodle_category_id !== $moodleId) {
                $changes[] = [
                    'kind' => 'MISMATCHED',
                    'syncId' => $mapping->id,
                    'moodleId' => $moodleId,
                    'name' => $live['name'],
                    'before' => ['moodleCategoryId' => $mapping->moodle_category_id, 'moodleCategoryName' => $mapping->moodle_category_name],
                    'after' => ['academicUnitId' => $unit->id, 'academicUnitName' => $unit->name, 'idnumber' => $idnumber],
                ];
                continue;
            }

            $beforeParentName = $mapping->parent_moodle_category_id !== null
                ? ($localRows->get((int) $mapping->parent_moodle_category_id)?->moodle_category_name)
                : null;

            $renamed = $mapping->moodle_category_name !== (string) $live['name'];
            $moved = (int) ($mapping->parent_moodle_category_id ?? 0) !== (int) ($live['parent'] ?? 0);
            // BACKEND_WORK_STILL_NEEDED (2026-09-14) B3g — a row flagged
            // REMOVED_IN_MOODLE whose category reappears in Moodle (same
            // name/parent as before it vanished) must still produce a
            // change, or it stays stuck at REMOVED_IN_MOODLE forever since
            // renamed/moved alone would both be false.
            $reappeared = $mapping->sync_status === 'REMOVED_IN_MOODLE';

            if ($renamed || $moved || $reappeared) {
                $before = ['name' => $mapping->moodle_category_name, 'parentName' => $beforeParentName];
                $after = ['name' => $live['name'], 'parentName' => $liveParentName];

                if ($renamed) {
                    $changes[] = ['kind' => 'RENAMED', 'syncId' => $mapping->id, 'moodleId' => $moodleId, 'name' => $live['name'], 'before' => $before, 'after' => $after];
                }
                if ($moved) {
                    $changes[] = ['kind' => 'MOVED', 'syncId' => $mapping->id, 'moodleId' => $moodleId, 'name' => $live['name'], 'before' => $before, 'after' => $after];
                }
                if ($reappeared && ! $renamed && ! $moved) {
                    // Reuses RENAMED as the "needs a write" signal — apply()
                    // funnels it through the same upsertCategoryMapping()
                    // path regardless of which of the three triggered it.
                    $changes[] = ['kind' => 'RENAMED', 'syncId' => $mapping->id, 'moodleId' => $moodleId, 'name' => $live['name'], 'before' => $before, 'after' => $after];
                }
            }
        }

        foreach ($localRows as $moodleId => $mapping) {
            if ($mapping->sync_status === 'REMOVED_IN_MOODLE') {
                continue; // already flagged, not a NEW change to report
            }
            if (! $liveCategories->has($moodleId)) {
                $changes[] = [
                    'kind' => 'REMOVED_IN_MOODLE',
                    'syncId' => $mapping->id,
                    'moodleId' => $moodleId,
                    'name' => $mapping->moodle_category_name,
                    'before' => ['name' => $mapping->moodle_category_name, 'parentName' => null],
                    'after' => null,
                ];
            }
        }

        return [$changes, $this->hashSnapshot($liveCategories->map(fn($c) => [
            'id' => (int) $c['id'],
            'name' => $c['name'],
            'parent' => (int) ($c['parent'] ?? 0),
            'idnumber' => (string) ($c['idnumber'] ?? ''),
        ])->values()->all())];
    }

    /** @param list<array<string, mixed>> $changes */
    /**
     * CREATE/RENAMED/MOVED all funnel through
     * MoodleSyncService::upsertCategoryMapping() — the same write path
     * pullCategories() uses, already fixed (2026-09-14) to correctly
     * re-point EITHER side of a moodle_category_id/academic_unit_id
     * collision instead of colliding on the unique constraint. A hand-
     * rolled second write path here (updating only name/parent by syncId,
     * as an earlier version of this method did) misses exactly that case:
     * a row can be stale on its OWN moodle_category_id, not just its
     * name/parent, if e.g. a category was deleted and recreated in Moodle
     * with the same idnumber but a new id. Fetching the live category
     * fresh (rather than trusting the preview's captured `after` values)
     * also means RENAMED and MOVED naturally converge on one write when
     * both apply to the same syncId, instead of two separate partial
     * updates racing each other.
     */
    private function applyCategoryChanges(array $changes): array
    {
        $created = $renamed = $moved = $markedRemoved = $needsMapping = 0;
        $touchedMoodleIds = [];

        foreach ($changes as $change) {
            if (in_array($change['kind'], ['CREATE', 'RENAMED', 'MOVED'], true)) {
                if (in_array($change['moodleId'], $touchedMoodleIds, true)) {
                    continue; // RENAMED + MOVED on the same syncId — already applied together above.
                }
                $touchedMoodleIds[] = $change['moodleId'];

                // core_course_get_categories' own `criteria` filter is not honoured
                // by this Moodle instance (verified: correctly-encoded
                // criteria[0][key]=id&criteria[0][value]=X still returns every
                // category) — filter the bulk list client-side, same as
                // MoodleSyncService::pullCategory() already does.
                $moodleId = $change['moodleId'];
                $live = collect($this->api->getCategories([['key' => 'id', 'value' => $moodleId]]))
                    ->first(fn (array $c) => (int) ($c['id'] ?? 0) === (int) $moodleId);
                if ($live === null) {
                    continue; // Vanished between preview and this exact write (rare — hash check already caught the common case).
                }
                $idnumber = (string) ($live['idnumber'] ?? '');
                $unitId = str_starts_with($idnumber, 'unit:') ? (int) substr($idnumber, 5) : null;
                if ($unitId === null || AcademicUnit::query()->find($unitId) === null) {
                    continue;
                }

                $this->sync->upsertCategoryMapping($unitId, $live, false, null);

                match ($change['kind']) {
                    'CREATE' => $created++,
                    'RENAMED' => $renamed++,
                    'MOVED' => $moved++,
                    default => null,
                };
                continue;
            }

            match ($change['kind']) {
                'REMOVED_IN_MOODLE' => (function () use ($change, &$markedRemoved) {
                    MoodleSyncCategory::query()->where('id', $change['syncId'])->update(['sync_status' => 'REMOVED_IN_MOODLE', 'removed_in_moodle_at' => now()]);
                    $markedRemoved++;
                })(),
                'NEEDS_MAPPING' => (function () use ($change, &$needsMapping) {
                    $type = \App\Models\Academic\AcademicUnitType::query()->where('code', 'UNMAPPED')->first();
                    $placeholder = AcademicUnit::query()->create(['type_id' => $type?->id, 'name' => $change['name'], 'is_active' => false]);
                    $this->sync->upsertCategoryMapping(
                        $placeholder->id,
                        ['id' => $change['moodleId'], 'name' => $change['name'], 'parent' => 0],
                        true,
                        "No idnumber on Moodle category '{$change['name']}' — cannot determine which AcademicUnit this corresponds to."
                    );
                    $needsMapping++;
                })(),
                // B3g's no-idnumber counterpart — reuses the SAME placeholder
                // AcademicUnit this row already points to (unlike
                // NEEDS_MAPPING, which always creates a fresh one), since
                // this is a previously-flagged row reappearing, not a new one.
                'REAPPEARED_UNMAPPED' => (function () use ($change, &$needsMapping) {
                    MoodleSyncCategory::query()->where('id', $change['syncId'])->update([
                        'sync_status' => 'SYNCED',
                        'needs_mapping' => true,
                        'moodle_category_name' => $change['name'],
                        'last_sync_at' => now(),
                        'removed_in_moodle_at' => null,
                    ]);
                    $needsMapping++;
                })(),
                // B23 — deliberately not handled: a MISMATCHED finding means
                // the mapping row itself points at the wrong category, so
                // there's no safe automatic write to make (apply()'s normal
                // writes all assume the mapping row is already correctly
                // keyed). Falls to the default no-op; needs a deliberate
                // admin "Re-link" via POST /moodle-sync/categories/{id}/resolve.
                'MISMATCHED' => null,
                default => null,
            };
        }

        return ['created' => $created, 'renamed' => $renamed, 'moved' => $moved, 'markedRemoved' => $markedRemoved, 'needsMapping' => $needsMapping];
    }

    // ------------------------------------------------------------------
    // Courses
    // ------------------------------------------------------------------

    /** @return array{0: list<array<string, mixed>>, 1: string} */
    private function diffCourses(): array
    {
        $liveCourses = $this->moodleDb->table('course')->where('id', '!=', 1)->get(['id', 'shortname', 'fullname', 'category']);
        $liveById = $liveCourses->keyBy('id');

        $categoryNameById = MoodleSyncCategory::query()->pluck('moodle_category_name', 'moodle_category_id');

        $localRows = MoodleSyncCourse::query()->get()->keyBy('moodle_course_id');

        $changes = [];

        foreach ($liveCourses as $live) {
            $mapping = $localRows->get($live->id);
            $liveCategoryName = $categoryNameById->get((int) ($live->category ?? 0));

            if ($mapping === null) {
                $changes[] = [
                    'kind' => 'CREATE',
                    'syncId' => null,
                    'moodleId' => $live->id,
                    'name' => $live->fullname,
                    'before' => null,
                    'after' => ['name' => $live->fullname, 'categoryName' => $liveCategoryName],
                ];
                continue;
            }

            $beforeCategoryName = $mapping->moodle_category_id !== null ? $categoryNameById->get((int) $mapping->moodle_category_id) : null;
            $renamed = $mapping->moodle_full_name !== (string) $live->fullname || $mapping->moodle_short_name !== (string) $live->shortname;
            $moved = (int) ($mapping->moodle_category_id ?? 0) !== (int) ($live->category ?? 0);
            $reappeared = $mapping->sync_status === 'REMOVED_IN_MOODLE'; // B3g, same reasoning as diffCategories().

            if ($renamed || $moved || $reappeared) {
                $before = ['name' => $mapping->moodle_full_name, 'categoryName' => $beforeCategoryName];
                $after = ['name' => $live->fullname, 'categoryName' => $liveCategoryName];

                if ($renamed) {
                    $changes[] = ['kind' => 'RENAMED', 'syncId' => $mapping->id, 'moodleId' => $live->id, 'name' => $live->fullname, 'before' => $before, 'after' => $after];
                }
                if ($moved) {
                    $changes[] = ['kind' => 'MOVED', 'syncId' => $mapping->id, 'moodleId' => $live->id, 'name' => $live->fullname, 'before' => $before, 'after' => $after];
                }
                if ($reappeared && ! $renamed && ! $moved) {
                    $changes[] = ['kind' => 'RENAMED', 'syncId' => $mapping->id, 'moodleId' => $live->id, 'name' => $live->fullname, 'before' => $before, 'after' => $after];
                }
            }
        }

        foreach ($localRows as $moodleId => $mapping) {
            if ($mapping->sync_status === 'REMOVED_IN_MOODLE') {
                continue;
            }
            if (! $liveById->has($moodleId)) {
                $changes[] = [
                    'kind' => 'REMOVED_IN_MOODLE',
                    'syncId' => $mapping->id,
                    'moodleId' => $moodleId,
                    'name' => $mapping->moodle_full_name,
                    'before' => ['name' => $mapping->moodle_full_name, 'categoryName' => null],
                    'after' => null,
                ];
            }
        }

        return [$changes, $this->hashSnapshot($liveCourses->map(fn($c) => ['id' => (int) $c->id, 'shortname' => (string) $c->shortname, 'fullname' => (string) $c->fullname, 'category' => (int) $c->category])->values()->all())];
    }

    /** @param list<array<string, mixed>> $changes */
    private function applyCourseChanges(array $changes): array
    {
        $renamed = $moved = $markedRemoved = $skippedCreate = 0;

        foreach ($changes as $change) {
            match ($change['kind']) {
                'RENAMED' => (function () use ($change, &$renamed) {
                    $live = $this->moodleDb->table('course')->where('id', $change['moodleId'])->first();
                    if ($live === null) {
                        return;
                    }
                    MoodleSyncCourse::query()->where('moodle_course_id', $change['moodleId'])->update([
                        'moodle_short_name' => (string) $live->shortname,
                        'moodle_full_name' => (string) $live->fullname,
                        'last_sync_at' => now(),
                        'sync_status' => 'SYNCED',
                        'removed_in_moodle_at' => null, // B3g — clears a stale flag if this row had reappeared after being marked removed.
                    ]);
                    $renamed++;
                })(),
                'MOVED' => (function () use ($change, &$moved) {
                    $live = $this->moodleDb->table('course')->where('id', $change['moodleId'])->first();
                    if ($live === null) {
                        return;
                    }
                    MoodleSyncCourse::query()->where('moodle_course_id', $change['moodleId'])->update([
                        'moodle_category_id' => $live->category,
                        'last_sync_at' => now(),
                        'sync_status' => 'SYNCED',
                        'removed_in_moodle_at' => null,
                    ]);
                    $moved++;
                })(),
                'REMOVED_IN_MOODLE' => (function () use ($change, &$markedRemoved) {
                    MoodleSyncCourse::query()->where('moodle_course_id', $change['moodleId'])->update(['sync_status' => 'REMOVED_IN_MOODLE', 'removed_in_moodle_at' => now()]);
                    $markedRemoved++;
                })(),
                // BACKEND_WORK_STILL_NEEDED (2026-09-14) B3c — CREATE for
                // courses is still deliberately not auto-applied (creating a
                // new local Course/CourseOffering from a bare Moodle row
                // needs the same best-effort placeholder decisions
                // pullCourses() already makes — credit units, level, etc.
                // — duplicating that here risks two divergent creation
                // paths for the same entity). What changed: apply() now
                // says so explicitly (skippedCreate) instead of silently
                // reporting nothing for a change the preview listed, so
                // preview and apply agree on what did and didn't happen.
                // Run "Course Sync - Pull All.bru" for new courses instead.
                'CREATE' => $skippedCreate++,
                default => null,
            };
        }

        return ['renamed' => $renamed, 'moved' => $moved, 'markedRemoved' => $markedRemoved, 'skippedCreate' => $skippedCreate];
    }

    // ------------------------------------------------------------------
    // Users
    // ------------------------------------------------------------------

    /** @return array{0: list<array<string, mixed>>, 1: string} */
    private function diffUsers(): array
    {
        $liveUsers = $this->moodleDb->table('user')
            ->where('deleted', 0)
            ->where('suspended', 0)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'username', 'email']);
        $liveById = $liveUsers->keyBy('id');

        $localRows = MoodleSyncUser::query()->get()->keyBy('moodle_user_id');

        $changes = [];

        foreach ($liveUsers as $live) {
            $mapping = $localRows->get($live->id);
            if ($mapping === null) {
                // BACKEND_WORK_STILL_NEEDED (2026-09-14) B3d — confirmed
                // intentional, not a gap: unlike categories, users have no
                // idnumber-style identity signal to resolve a fresh Moodle
                // account against a portal User from inside this diff.
                // Unmatched-but-not-yet-mapped users are already surfaced by
                // GET /moodle-sync/users/unmatched (email-based matching)
                // — reconcile only tracks drift on EXISTING mappings, never
                // CREATE/NEEDS_MAPPING for users. First-time matching stays
                // User Sync - Pull's job permanently, not a future addition
                // here.
                continue;
            }

            $renamed = $mapping->moodle_username !== (string) $live->username;
            $reappeared = $mapping->sync_status === 'REMOVED_IN_MOODLE'; // B3g, same reasoning as diffCategories().
            if ($renamed || $reappeared) {
                $changes[] = [
                    'kind' => 'RENAMED',
                    'syncId' => $mapping->id,
                    'moodleId' => $live->id,
                    'name' => $live->username,
                    'before' => ['name' => $mapping->moodle_username, 'role' => $mapping->moodle_role],
                    'after' => ['name' => $live->username, 'role' => $mapping->moodle_role],
                ];
            }
        }

        foreach ($localRows as $moodleId => $mapping) {
            if ($mapping->sync_status === 'REMOVED_IN_MOODLE') {
                continue;
            }
            if (! $liveById->has($moodleId)) {
                $changes[] = [
                    'kind' => 'REMOVED_IN_MOODLE',
                    'syncId' => $mapping->id,
                    'moodleId' => $moodleId,
                    'name' => $mapping->moodle_username,
                    'before' => ['name' => $mapping->moodle_username, 'role' => $mapping->moodle_role],
                    'after' => null,
                ];
            }
        }

        return [$changes, $this->hashSnapshot($liveUsers->map(fn($u) => ['id' => (int) $u->id, 'username' => (string) $u->username, 'email' => (string) $u->email])->values()->all())];
    }

    /** @param list<array<string, mixed>> $changes */
    private function applyUserChanges(array $changes): array
    {
        $renamed = $markedRemoved = 0;

        foreach ($changes as $change) {
            match ($change['kind']) {
                'RENAMED' => (function () use ($change, &$renamed) {
                    MoodleSyncUser::query()->where('id', $change['syncId'])->update([
                        'moodle_username' => $change['after']['name'],
                        'last_sync_at' => now(),
                        'sync_status' => 'SYNCED',
                        'removed_in_moodle_at' => null,
                    ]);
                    $renamed++;
                })(),
                'REMOVED_IN_MOODLE' => (function () use ($change, &$markedRemoved) {
                    MoodleSyncUser::query()->where('id', $change['syncId'])->update(['sync_status' => 'REMOVED_IN_MOODLE', 'removed_in_moodle_at' => now()]);
                    $markedRemoved++;
                })(),
                default => null,
            };
        }

        return ['renamed' => $renamed, 'markedRemoved' => $markedRemoved];
    }

    // ------------------------------------------------------------------
    // Reset
    // ------------------------------------------------------------------

    public function reset(string $module, bool $repull, User $admin): array
    {
        // BACKEND_WORK_STILL_NEEDED (2026-09-14) B3e/f. A file-cache flag
        // (not a new table — this is a short-lived, single-purpose lock,
        // not state anyone needs to list/report on the way the drift scan's
        // own progress does) covers both asks together: (f) refuses a
        // second reset for the same module while one's still in flight, and
        // its release inside the deferred closure below is what makes (e)'s
        // deferral safe to guard at all.
        $lockKey = \App\Http\Middleware\GuardMoodleSyncOperation::key($module);
        abort_unless(Cache::add($lockKey, true, now()->addMinutes(\App\Http\Middleware\GuardMoodleSyncOperation::TTL_MINUTES)), Response::HTTP_CONFLICT, 'SYNC_IN_PROGRESS');

        $model = match ($module) {
            'assessments' => \App\Models\MoodleSync\MoodleSyncAssessment::class,
            'calendar' => MoodleSyncCalendarEvent::class,
            'grades' => MoodleSyncGrade::class,
        };

        $deleted = $model::query()->count();
        $model::query()->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => $model, 'entityId' => 0, 'newValues' => ['module' => $module, 'direction' => 'RESET', 'deleted' => $deleted, 'repull' => $repull]]);
        Log::info('Moodle sync module reset', ['module' => $module, 'deleted' => $deleted, 'repull' => $repull, 'adminId' => $admin->id]);

        if (! $repull) {
            Cache::forget($lockKey);

            return ['module' => $module, 'deleted' => $deleted, 'repullQueued' => false];
        }

        // API_CONTRACTS.md §2 calls this "queued" (202, deleted: null) so
        // the caller doesn't wait on a synchronous wipe-then-repull. This
        // app's QUEUE_CONNECTION is `sync` (no app/Jobs directory exists
        // anywhere in this codebase either) — introducing real queue
        // infrastructure for this one call site would be new architecture
        // for no actual behavior change vs. what's here now: the repull
        // itself runs via dispatch(...)->afterResponse() (same deferral
        // EnrollmentDriftService::startScan() already uses), so a large
        // re-pull can't hold the request/response open — was previously
        // run synchronously inline, which is what B3e flagged. The
        // 202/deleted:null response shape is kept so this doesn't need to
        // change again if a real queue driver is ever configured.
        $adminId = $admin->id;
        dispatch(function () use ($module, $adminId, $lockKey) {
            try {
                $admin = User::query()->find($adminId);
                if ($admin === null) {
                    Log::warning('Moodle sync reset repull skipped — admin user no longer exists', ['module' => $module, 'adminId' => $adminId]);

                    return;
                }
                match ($module) {
                    'assessments' => $this->sync->pullAllAssessments($admin),
                    'calendar' => $this->sync->pullCalendarEvents(null, $admin),
                    'grades' => $this->sync->pullAllGrades($admin),
                };
                Log::info('Moodle sync reset repull completed', ['module' => $module]);
            } catch (Throwable $e) {
                Log::error('Moodle sync reset repull failed', ['module' => $module, 'error' => $e->getMessage()]);
            } finally {
                Cache::forget($lockKey);
            }
        })->afterResponse();

        return ['module' => $module, 'deleted' => null, 'repullQueued' => true];
    }

    // ------------------------------------------------------------------
    // Shared
    // ------------------------------------------------------------------

    /** @param list<array<string, mixed>> $changes */
    private function summarize(array $changes): array
    {
        $counts = ['toCreate' => 0, 'renamed' => 0, 'moved' => 0, 'removedInMoodle' => 0, 'needsMapping' => 0];

        foreach ($changes as $change) {
            match ($change['kind']) {
                'CREATE' => $counts['toCreate']++,
                'RENAMED' => $counts['renamed']++,
                'MOVED' => $counts['moved']++,
                'REMOVED_IN_MOODLE' => $counts['removedInMoodle']++,
                'NEEDS_MAPPING', 'REAPPEARED_UNMAPPED' => $counts['needsMapping']++,
                default => null,
            };
        }

        $counts['unchanged'] = null; // computed by the caller if it tracks a total; left null here since this service doesn't count "same" rows explicitly.

        return $counts;
    }

    private function hashSnapshot(array $normalized): string
    {
        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }
}
