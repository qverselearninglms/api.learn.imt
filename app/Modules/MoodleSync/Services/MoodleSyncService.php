<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncAssessment;
use App\Models\MoodleSync\MoodleSyncCalendarEvent;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\MoodleSync\MoodleSyncCohort;
use App\Models\MoodleSync\MoodleSyncCohortMember;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncLecturerAssignment;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\Academic\Services\AcademicService;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Support\MoodleTutors;
use App\Modules\MoodleSync\Support\MoodleUserActions;
use App\Modules\MoodleSync\Support\MoodleUserProfile;
use App\Modules\MoodleSync\Support\MoodleUserSkip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * moodle_sync_workflow.md. Bidirectional sync between the portal and Moodle
 * LMS. PUSH (writes into Moodle) stays on MoodleApiClient's web-service
 * calls throughout — direct writes to Moodle's tables would bypass its own
 * event/cache/gradebook-recalc logic. PULL (reads) is being migrated
 * domain-by-domain to read straight from Moodle's own database via
 * MoodleDbReader instead (see pullGrades()) - faster and avoids depending
 * on Moodle web-service functions being enabled. Every push/pull call is
 * wrapped so a Moodle-side failure records FAILED + syncError per workflow
 * §13, rather than throwing a 500.
 */
class MoodleSyncService
{
    private const ENTITY_MODELS = [
        'faculty' => Faculty::class,
        'department' => Department::class,
        'program' => Program::class,
        'level' => Level::class,
        'semester' => Semester::class,
        // A18 (2026-09-15).
        'major_program' => MajorProgram::class,
    ];

    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly AuditService $audit,
        private readonly MoodleDbReader $moodleDb,
        private readonly AcademicService $academic,
        private readonly CategoryEntityFactory $entities,
    ) {
    }

    // ─── Category Sync (generic AcademicUnit tree) ─────────────

    /**
     * api-v2.md §"Moodle Category Sync" POST /push. Pushes exactly one
     * AcademicUnit node, using its idnumber ("unit:{id}") so a future pull
     * can match it unambiguously regardless of tree depth or shape. The
     * parent Moodle category is resolved from the unit's OWN parent_id —
     * that parent must already be pushed (or this is a root node), which
     * is what makes pushCategorySubtree()'s breadth-first walk correct.
     */
    public function pushCategory(int $academicUnitId, User $admin): MoodleSyncCategory
    {
        $unit = AcademicUnit::query()->findOrFail($academicUnitId);
        $name = strtoupper($unit->name);
        $idnumber = "unit:{$unit->id}";

        $parentMoodleCategoryId = null;
        if ($unit->parent_id !== null) {
            $parentMapping = MoodleSyncCategory::query()->where('academic_unit_id', $unit->parent_id)->first();
            abort_if($parentMapping === null, Response::HTTP_BAD_REQUEST, 'Parent AcademicUnit has not been pushed to Moodle yet — push it first, or use push-subtree.');
            $parentMoodleCategoryId = $parentMapping->moodle_category_id;
        }

        $mapping = MoodleSyncCategory::query()->firstOrNew(['academic_unit_id' => $unit->id]);
        $old = $mapping->exists ? $mapping->only(['sync_status', 'moodle_category_id', 'sync_error']) : null;
        $mapping->fill(['moodle_category_name' => $name, 'parent_moodle_category_id' => $parentMoodleCategoryId, 'sync_direction' => 'PUSH', 'needs_mapping' => false]);

        try {
            $result = $this->api->createCategories([['name' => $name, 'parent' => $parentMoodleCategoryId ?? 0, 'idnumber' => $idnumber]]);
            $moodleCategoryId = $result[0]['id'] ?? null;
            abort_if($moodleCategoryId === null, Response::HTTP_BAD_GATEWAY, 'Moodle did not return a category id.');

            $mapping->moodle_category_id = $moodleCategoryId;
            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCategory', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['academicUnitId' => $unit->id, 'status' => $mapping->sync_status, 'moodleCategoryId' => $mapping->moodle_category_id, 'syncError' => $mapping->sync_error]]);
        Log::info('Category push attempted', ['academicUnitId' => $unit->id, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * api-v2.md §"Moodle Category Sync" POST /push-subtree/{rootUnitId} —
     * pushes a node and its entire subtree, breadth-first (root first),
     * so each child's pushCategory() call always finds its parent already
     * mapped. Replaces the old pushHierarchy(facultyId) — this walks
     * whatever depth/shape the AcademicUnit tree actually has, instead of
     * assuming a fixed Faculty->Department->Program shape.
     */
    public function pushCategorySubtree(int $rootUnitId, User $admin): array
    {
        AcademicUnit::query()->findOrFail($rootUnitId);

        $pushed = [];
        $queue = [$rootUnitId];

        while ($queue !== []) {
            $unitId = array_shift($queue);
            $pushed[] = $this->pushCategory($unitId, $admin);

            $childIds = AcademicUnit::query()->where('parent_id', $unitId)->pluck('id')->all();
            array_push($queue, ...$childIds);
        }

        Log::info('Category subtree pushed', ['rootUnitId' => $rootUnitId, 'count' => count($pushed)]);

        return $pushed;
    }

    /**
     * api-v2.md §"Moodle Category Sync" POST /pull — always tries to match
     * by idnumber first ("unit:{id}", generalizes cleanly to any tree
     * depth/shape); a top-level (parent=0) category with no idnumber still
     * auto-onboards as a new Faculty, same as before, since that's the
     * unambiguous "first category ever synced" case; anything else with no
     * idnumber gets a placeholder AcademicUnit + is flagged needs_mapping
     * for GET /needs-mapping + POST /{id}/resolve, instead of being
     * silently dropped as FAILED.
     *
     * Hidden categories (2026-10-08): this pulls ALL categories Moodle
     * returns, hidden ones included, and stores every one — a hidden
     * category is still a real node (its children, parent links and
     * reconcile all depend on it being mapped). What changes is DISPLAY:
     * each row's `moodle_visible` is set from Moodle on every pull (see
     * isVisibleInMoodle()), and GET /moodle-sync/categories and
     * GET /needs-mapping list only rows with moodle_visible = true unless
     * the caller passes ?includeHidden=1. Un-hiding a category in Moodle
     * and pulling again brings it back on screen; nothing is deleted.
     */
    public function pullCategories(User $admin): array
    {
        try {
            $categories = $this->api->getCategories();
        } catch (Throwable $e) {
            Log::warning('Category pull failed', ['error' => $e->getMessage()]);
            $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCategory', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'error' => $e->getMessage()]]);

            return ['matched_by_idnumber' => 0, 'updated' => 0, 'needs_mapping' => 0, 'error' => $e->getMessage()];
        }

        $matched = 0;
        $updated = 0;
        $needsMapping = 0;
        $hidden = 0;

        $byId = collect($categories)->keyBy(fn (array $c) => (int) $c['id'])->all();

        foreach ($categories as $category) {
            // Overwrite Moodle's own per-category flag with the EFFECTIVE
            // visibility (itself AND every ancestor), so upsertCategoryMapping()
            // stores what an end user in Moodle would actually see.
            $category['visible'] = $this->isVisibleInMoodle($category, $byId);
            if (! $category['visible']) {
                $hidden++;
            }

            match ($this->syncPulledCategory($category)) {
                'updated' => $updated++,
                'needs_mapping' => $needsMapping++,
                'matched_by_idnumber' => $matched++,
            };
        }

        // `hidden` = how many of the pulled categories are hidden in Moodle —
        // stored like the rest, just not listed on the Categories screen.
        $result = ['matched_by_idnumber' => $matched, 'updated' => $updated, 'needs_mapping' => $needsMapping, 'hidden' => $hidden];
        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCategory', 'entityId' => 0, 'newValues' => array_merge(['direction' => 'PULL'], $result)]);
        Log::info('Categories pulled', $result);

        return $result;
    }

    /**
     * Whether a pulled Moodle category is visible to Moodle users.
     *
     * Moodle's core_course_get_categories returns every category with a
     * `visible` flag (1 = shown, 0 = hidden by an admin via the eye icon)
     * and a `path` of its ancestor ids, e.g. "/3/7/12". A category counts
     * as visible here only if it AND every ancestor on that path is
     * visible — a category under a hidden parent is hidden in Moodle too,
     * even if its own flag still says 1. Ancestors missing from $byId
     * (e.g. a single-category pull) are skipped, so the category's own
     * flag decides. A missing `visible` key is treated as visible.
     *
     * Note: Moodle only returns hidden categories at all when the web
     * service token's user has moodle/category:viewhiddencategories; without
     * it, hidden ones never reach this method and are simply not stored.
     *
     * @param array<string, mixed> $category
     * @param array<int, array<string, mixed>> $byId Every pulled category, keyed by Moodle id.
     */
    private function isVisibleInMoodle(array $category, array $byId = []): bool
    {
        if (! (bool) ($category['visible'] ?? true)) {
            return false;
        }

        $ancestorIds = array_filter(array_map('intval', explode('/', (string) ($category['path'] ?? ''))));
        foreach ($ancestorIds as $ancestorId) {
            if ($ancestorId !== (int) $category['id'] && isset($byId[$ancestorId]) && ! (bool) ($byId[$ancestorId]['visible'] ?? true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Upserts a single pulled Moodle category into the mapping table.
     * Factored out so pullCategory() below can reuse it against one match.
     *
     * Matching strategy — corrected to match portal-laravel.zip's
     * AcademicUnitMoodleSyncService::pullCategories() after a direct
     * line-by-line comparison against it (see the fix report for what
     * changed and why): idnumber is checked FIRST, every time, even for a
     * moodle_category_id that already has a row — so a category flagged
     * needs_mapping on one pull can self-heal on a later pull once it's
     * given an idnumber (by push, or by resolveCategory()'s write-back
     * below), rather than being stuck once flagged. The previous version's
     * "no idnumber but parent=0 → auto-create a Faculty" shortcut is
     * removed entirely: with SECONDARY_SCHOOL/POSTGRADUATE structures now
     * real, a top-level category is no longer reliably a Faculty — it
     * could be a School, a Section, anything — so every unmatched category
     * (any depth) is flagged for manual resolution instead of guessed at.
     *
     * @param array<string, mixed> $category
     */
    private function syncPulledCategory(array $category): string
    {
        $idnumber = (string) ($category['idnumber'] ?? '');
        if (str_starts_with($idnumber, 'unit:')) {
            $unit = AcademicUnit::query()->find((int) substr($idnumber, 5));
            if ($unit !== null) {
                $wasExisting = MoodleSyncCategory::query()->where('academic_unit_id', $unit->id)->exists();
                $this->upsertCategoryMapping($unit->id, $category, false, null);

                return $wasExisting ? 'updated' : 'matched_by_idnumber';
            }
        }

        $existing = MoodleSyncCategory::query()->where('moodle_category_id', $category['id'])->first();
        if ($existing !== null && !$existing->needs_mapping) {
            $existing->update(['moodle_category_name' => $category['name'], 'moodle_visible' => $this->isVisibleInMoodle($category), 'last_sync_at' => now(), 'sync_status' => 'SYNCED']);

            return 'updated';
        }

        // No (resolvable) idnumber, nothing to match — create/keep a
        // placeholder structural unit (academic_unit_id is NOT NULL, and
        // inactive until an admin resolves it — matches the reference's
        // is_active=false convention) so an admin can resolve it via
        // POST /moodle-sync/categories/{id}/resolve instead of the row
        // being silently unrepresentable.
        $parentUnitId = MoodleSyncCategory::query()->where('moodle_category_id', $category['parent'] ?? 0)->value('academic_unit_id');
        $placeholder = $existing?->academicUnit ?? AcademicUnit::query()->create([
            'type_id' => AcademicUnitType::query()->where('code', 'UNMAPPED')->first()?->id,
            'parent_id' => $parentUnitId,
            'name' => $category['name'],
            'is_active' => false,
        ]);

        // sync_error references the MoodleSyncCategory mapping's OWN id
        // (what the {category} route param in the resolve URL actually
        // binds against), not the placeholder AcademicUnit's id — those
        // are two different rows/ids, easy to conflate since both get
        // created in the same breath here.
        $mapping = $this->upsertCategoryMapping($placeholder->id, $category, true, null);
        $mapping->update(['sync_error' => "No idnumber on Moodle category '{$category['name']}' — cannot determine which AcademicUnit this corresponds to. Resolve manually via POST /moodle-sync/categories/{$mapping->id}/resolve."]);

        return 'needs_mapping';
    }

    /**
     * `moodle_category_id` and `academic_unit_id` are BOTH unique on this
     * table (2026_08_25_000009). updateOrCreate() below only matches on
     * academic_unit_id, so writing (academicUnitId, category['id']) can
     * collide two different ways when prior pulls/resolves left the table
     * in a tangled state:
     *  - some OTHER row already holds this moodle_category_id under a
     *    different academic_unit_id (confirmed live 2026-09-14: "Duplicate
     *    entry '2' for key '..._moodle_category_id_unique'"), and/or
     *  - some OTHER row already holds this academic_unit_id under a
     *    different moodle_category_id (confirmed live 2026-09-14, one
     *    request later, after fixing the first case alone: "Duplicate
     *    entry '9' for key '..._academic_unit_id_unique'" — the first fix
     *    only re-pointed the row, which itself collided with a second
     *    stale row already sitting on the target academic_unit_id).
     * Both stale rows are cleared before the write, inside the same
     * transaction. This is safe to do unconditionally: pullCategories()
     * loops over every category Moodle currently reports, so if a cleared
     * row's old moodle_category_id still legitimately exists in Moodle,
     * that category gets its own correct row (matched or needs_mapping)
     * from its own iteration of this same pull — nothing is lost, only a
     * stale identity claim is dropped in favor of Moodle's current state.
     */
    /** Public — MoodleReconcileService::applyCategoryChanges() reuses this exact write path (correctly handles both unique-constraint collision shapes) instead of a second, easier-to-get-wrong direct-write path. */
    public function upsertCategoryMapping(int $academicUnitId, array $category, bool $needsMapping, ?string $syncError): MoodleSyncCategory
    {
        return DB::transaction(function () use ($academicUnitId, $category, $needsMapping, $syncError) {
            MoodleSyncCategory::query()
                ->where(function ($query) use ($academicUnitId, $category) {
                    $query->where(function ($q) use ($academicUnitId, $category) {
                        $q->where('moodle_category_id', $category['id'])
                            ->where('academic_unit_id', '!=', $academicUnitId);
                    })->orWhere(function ($q) use ($academicUnitId, $category) {
                        $q->where('academic_unit_id', $academicUnitId)
                            ->where('moodle_category_id', '!=', $category['id']);
                    });
                })
                ->delete();

            $mapping = MoodleSyncCategory::query()->updateOrCreate(
                ['academic_unit_id' => $academicUnitId],
                [
                    'moodle_category_id' => $category['id'],
                    'moodle_category_name' => $category['name'],
                    'parent_moodle_category_id' => (int) ($category['parent'] ?? 0) ?: null,
                    'sync_status' => 'SYNCED',
                    'sync_direction' => 'PULL',
                    'needs_mapping' => $needsMapping,
                    // Hidden-category display filter — see pullCategories().
                    // Every caller passes a raw Moodle category array, whose
                    // `visible` flag (effective visibility, when coming from
                    // pullCategories()) is stored as-is.
                    'moodle_visible' => $this->isVisibleInMoodle($category),
                    'sync_error' => $syncError,
                    'last_sync_at' => now(),
                    // BACKEND_WORK_STILL_NEEDED (2026-09-14) B3g — a category
                    // that reappears in Moodle after being flagged
                    // REMOVED_IN_MOODLE must clear back to a real timestamp-
                    // free SYNCED row, not carry the stale flag/timestamp
                    // forward forever.
                    'removed_in_moodle_at' => null,
                ]
            );

            // A41/B23 (found live 2026-09-23/28) — this path (an
            // already-idnumber'd category matched directly, or a plain
            // moodle_category_id match on a later pull) recorded
            // parent_moodle_category_id on the mapping but never propagated
            // it onto the real AcademicUnit.parent_id, so every synced node
            // landed at root regardless of its true Moodle nesting — only
            // the brand-new-placeholder path and the manual resolve()
            // path ever set it. Mirrors syncPulledCategory()'s own
            // placeholder-parent lookup and resolveCategory()'s
            // linkedEntity-parent lookup exactly. Deliberately only fills a
            // NULL parent_id — never overwrites one already set (whether
            // by an earlier pull, a manual resolve, or an admin's own
            // "Edit Node -> Parent Node" correction in the Academic
            // Structure UI), so a routine re-pull can't silently undo a
            // deliberate correction.
            $unit = $mapping->academicUnit;
            if ($unit !== null && $unit->parent_id === null && $mapping->parent_moodle_category_id !== null) {
                $parentUnitId = MoodleSyncCategory::query()
                    ->where('moodle_category_id', $mapping->parent_moodle_category_id)
                    ->where('academic_unit_id', '!=', $unit->id)
                    ->value('academic_unit_id');
                if ($parentUnitId !== null) {
                    $unit->update(['parent_id' => $parentUnitId]);
                }
            }

            return $mapping;
        });
    }

    /**
     * MoodleApiClient has no single-category-fetch web-service call (only bulk
     * core_course_get_categories), so a "pull specific ID" filters the bulk list down to
     * the one matching record instead of silently syncing everything like pullCategories().
     */
    public function pullCategory(int $moodleCategoryId, User $admin): array
    {
        try {
            $categories = $this->api->getCategories([['key' => 'id', 'value' => $moodleCategoryId]]);
        } catch (Throwable $e) {
            Log::warning('Category pull failed', ['moodleCategoryId' => $moodleCategoryId, 'error' => $e->getMessage()]);

            return ['matched_by_idnumber' => 0, 'updated' => 0, 'needs_mapping' => 0, 'error' => $e->getMessage()];
        }

        $match = collect($categories)->first(fn (array $c) => (int) ($c['id'] ?? 0) === $moodleCategoryId);

        if ($match === null) {
            return ['matched_by_idnumber' => 0, 'updated' => 0, 'needs_mapping' => 0, 'error' => "Moodle category {$moodleCategoryId} not found."];
        }

        $result = ['matched_by_idnumber' => 0, 'updated' => 0, 'needs_mapping' => 0, 'hidden' => $this->isVisibleInMoodle($match) ? 0 : 1];
        $result[$this->syncPulledCategory($match)]++;

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCategory', 'entityId' => 0, 'newValues' => array_merge(['direction' => 'PULL', 'moodleCategoryId' => $moodleCategoryId], $result)]);
        Log::info('Category pulled', array_merge(['moodleCategoryId' => $moodleCategoryId], $result));

        return $result;
    }

    /**
     * api-v2.md §"Moodle Category Sync" POST /{id}/resolve — either
     * re-points this mapping at a different existing entity's mirror
     * AcademicUnit, or fixes the placeholder unit's own type/parent in
     * place (leaving academic_unit_id unchanged).
     */
    public function resolveCategory(int $mappingId, array $resolution, User $admin): MoodleSyncCategory
    {
        $mapping = MoodleSyncCategory::query()->findOrFail($mappingId);
        $old = $mapping->only(['academic_unit_id', 'needs_mapping', 'sync_error']);

        if (isset($resolution['linkedEntity'])) {
            // Direct request, 2026-09-24 (found live — every synced
            // AcademicUnit was landing at root): same parent lookup
            // syncPulledCategory()'s placeholder path already does —
            // this category's own parent_moodle_category_id resolved to
            // ITS mapping's academic_unit_id, if that parent has itself
            // already been resolved/pulled. findOrCreateMirrorUnit()
            // below previously hardcoded parent_id to null unconditionally.
            $parentUnitId = $mapping->parent_moodle_category_id === null
                ? null
                : MoodleSyncCategory::query()->where('moodle_category_id', $mapping->parent_moodle_category_id)->value('academic_unit_id');

            // linkedEntity.create (2026-10-09): make the entity first, then link it exactly like an existing one.
            if (isset($resolution['linkedEntity']['create'])) {
                $resolution['linkedEntity']['id'] = $this->createLinkedEntity($resolution['linkedEntity']['type'], $resolution['linkedEntity']['create'], $parentUnitId);
            }

            $unit = $this->findOrCreateMirrorUnit($resolution['linkedEntity']['type'], (int) $resolution['linkedEntity']['id'], $parentUnitId);
            $alreadyMirrored = MoodleSyncCategory::query()->where('academic_unit_id', $unit->id)->where('id', '!=', $mapping->id)->exists();
            abort_if($alreadyMirrored, Response::HTTP_UNPROCESSABLE_ENTITY, 'That entity is already mirrored by another AcademicUnit.');

            $placeholderId = $mapping->academic_unit_id;
            $mapping->update(['academic_unit_id' => $unit->id, 'needs_mapping' => false, 'sync_error' => null]);

            // Found live 2026-10-09: resolving the ODFL / Part-Time root
            // categories to their major programs re-pointed the mapping to a new
            // unit, but every category pulled under them still hung off the old
            // placeholder, so the portal tree showed them under the wrong parent
            // ("8 mappings look wrong"). Move the placeholder's children along.
            if ($placeholderId !== null && $placeholderId !== $unit->id) {
                AcademicUnit::query()->where('parent_id', $placeholderId)->where('id', '!=', $unit->id)->update(['parent_id' => $unit->id]);
            }
        } else {
            $typeId = AcademicUnitType::query()->where('code', $resolution['typeCode'])->firstOrFail()->id;
            $mapping->loadMissing('academicUnit')->academicUnit?->update(['type_id' => $typeId, 'parent_id' => $resolution['parentId'] ?? null, 'is_active' => true]);
            $mapping->update(['needs_mapping' => false, 'sync_error' => null]);
        }

        // Write the "unit:{id}" idnumber back onto the Moodle-side category
        // — without this, the next pull would find no idnumber, fail to
        // match, and re-flag this exact row needs_mapping again, silently
        // undoing the resolution just made. Non-fatal: the local
        // resolution already succeeded and is the source of truth; a
        // Moodle-side write failure here just means the NEXT pull will
        // need this same manual resolution repeated.
        try {
            $this->api->updateCategories([['id' => $mapping->moodle_category_id, 'idnumber' => "unit:{$mapping->fresh()->academic_unit_id}"]]);
        } catch (Throwable $e) {
            Log::warning('Could not write idnumber back to Moodle after manual category resolution', ['mappingId' => $mapping->id, 'moodleCategoryId' => $mapping->moodle_category_id, 'error' => $e->getMessage()]);
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'MoodleSyncCategory', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => $mapping->only(['academic_unit_id', 'needs_mapping', 'sync_error'])]);
        Log::info('Category mapping resolved', ['mappingId' => $mapping->id, 'adminId' => $admin->id]);

        return $mapping->fresh();
    }

    /**
     * Resolve's `linkedEntity.create` shape: creates (or reuses a same-named)
     * faculty/department/program through the same CategoryEntityFactory auto-map
     * uses. Its parent faculty/department and major program are read from the
     * category's mapped Moodle parent, so it lands in the right place.
     *
     * @param array<string, mixed> $data
     */
    private function createLinkedEntity(string $type, array $data, ?int $parentUnitId): int
    {
        $ancestors = $this->entities->ancestorEntityIds($parentUnitId);
        $majorProgramId = $this->majorProgramIdForUnit($parentUnitId);
        $data['code'] = isset($data['code']) ? strtoupper($data['code']) : null;

        return match ($type) {
            'faculty' => $this->entities->faculty($data, $majorProgramId)->id,
            'department' => $this->entities->department($data, $ancestors['facultyId'], $majorProgramId, $parentUnitId)->id,
            'program' => $this->entities->program($data, $ancestors['departmentId'], $majorProgramId, $parentUnitId)->id,
        };
    }

    /** Major program a unit sits under: the nearest ancestor's major_program_id, or its faculty's. */
    private function majorProgramIdForUnit(?int $unitId): ?int
    {
        $hops = 0;
        while ($unitId !== null && $hops++ < 30) {
            $unit = AcademicUnit::query()->with('faculty')->find($unitId);
            if ($unit === null) {
                return null;
            }
            $found = $unit->major_program_id ?? $unit->faculty?->major_program_id;
            if ($found !== null) {
                return (int) $found;
            }
            $unitId = $unit->parent_id;
        }

        return null;
    }

    /**
     * Finds the existing mirror AcademicUnit for a real entity, or creates
     * one on the fly if it was never mirrored. $parentUnitId, added
     * 2026-09-24, is only applied on a fresh CREATE (firstOrCreate's own
     * semantics) — an already-existing mirror unit's parent_id is
     * self-healed separately, right below, so a unit mirrored before this
     * fix existed still gets corrected the next time its category is
     * resolved, not just a brand-new one.
     */
    private function findOrCreateMirrorUnit(string $type, int $id, ?int $parentUnitId = null): AcademicUnit
    {
        $modelClass = self::ENTITY_MODELS[$type] ?? null;
        abort_if($modelClass === null, Response::HTTP_BAD_REQUEST, 'Unknown linkedEntity type.');

        $entity = $modelClass::query()->findOrFail($id);
        $column = "{$type}_id";
        $typeId = AcademicUnitType::query()->where('code', strtoupper($type))->first()?->id;

        $unit = AcademicUnit::query()->firstOrCreate([$column => $id], ['type_id' => $typeId, 'parent_id' => $parentUnitId, 'name' => $entity->name]);

        if ($parentUnitId !== null && $unit->parent_id === null) {
            $unit->update(['parent_id' => $parentUnitId]);
        }

        return $unit;
    }

    /**
     * One-off repair for data already synced/resolved before the
     * 2026-09-24 fix above existed — direct request: "ideally also a
     * one-off backfill/repair endpoint... for institutions whose data is
     * already in this flat state, so it doesn't require hand
     * re-parenting through the UI one node at a time." Walks every
     * MoodleSyncCategory row that has a real parent
     * (parent_moodle_category_id set) and, wherever that parent has
     * itself already been synced/resolved to a real AcademicUnit,
     * corrects the child's AcademicUnit.parent_id to point at it —
     * exactly the join this file's own docblock evidence already did by
     * hand to reconstruct the intended tree. Idempotent and safe to run
     * repeatedly: only ever touches a unit whose parent_id doesn't
     * already match the resolved value, never overwrites a
     * deliberately-different manual re-parent (e.g. via the Edit Node ->
     * Parent Node UI, A19) with something that happens to disagree.
     *
     * @return array{checked: int, fixed: int, skippedAlreadyCorrect: int}
     */
    /**
     * B23 (found live 2026-09-28) — this had no dry-run and trusted the
     * mappings unconditionally, so a crossed/mis-keyed mapping (a real,
     * confirmed-live occurrence — see this same report) could move a
     * MAJOR_PROGRAM root under one of its own descendants (a cycle) or
     * move it under an unrelated node entirely. Now: $dryRun previews
     * every change without applying any of them; a move that would touch
     * a MAJOR_PROGRAM-linked unit (major_program_id set — these are
     * roots by design, per A18/the linkedEntity "major_program" type) or
     * would create a cycle is always refused and reported separately,
     * dry-run or not.
     */
    public function repairAcademicUnitHierarchy(User $admin, bool $dryRun = false): array
    {
        $categories = MoodleSyncCategory::query()->whereNotNull('parent_moodle_category_id')->with('academicUnit')->get();

        $fixed = 0;
        $alreadyCorrect = 0;
        $skippedMajorProgram = [];
        $skippedWouldCycle = [];

        foreach ($categories as $category) {
            $unit = $category->academicUnit;
            if ($unit === null) {
                continue;
            }

            $parentUnitId = MoodleSyncCategory::query()->where('moodle_category_id', $category->parent_moodle_category_id)->value('academic_unit_id');
            if ($parentUnitId === null) {
                // The parent category itself hasn't been synced/resolved
                // yet — nothing to point at. A later run of this same
                // repair, after that parent is resolved, will pick this
                // row up correctly.
                continue;
            }

            if ((int) $unit->parent_id === (int) $parentUnitId) {
                $alreadyCorrect++;
                continue;
            }

            if ($unit->major_program_id !== null) {
                $skippedMajorProgram[] = ['academicUnitId' => $unit->id, 'name' => $unit->name, 'attemptedParentId' => $parentUnitId];
                continue;
            }

            if ($this->wouldCreateCycle($unit->id, $parentUnitId)) {
                $skippedWouldCycle[] = ['academicUnitId' => $unit->id, 'name' => $unit->name, 'attemptedParentId' => $parentUnitId];
                continue;
            }

            if (! $dryRun) {
                $unit->update(['parent_id' => $parentUnitId]);
            }
            $fixed++;
        }

        if (! $dryRun) {
            $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'AcademicUnit', 'entityId' => 0, 'newValues' => ['direction' => 'REPAIR_HIERARCHY', 'checked' => $categories->count(), 'fixed' => $fixed]]);
            Log::info('Academic unit hierarchy repaired from Moodle category parents', ['checked' => $categories->count(), 'fixed' => $fixed, 'alreadyCorrect' => $alreadyCorrect]);
        }

        return [
            'dryRun' => $dryRun,
            'checked' => $categories->count(),
            $dryRun ? 'wouldFix' : 'fixed' => $fixed,
            'skippedAlreadyCorrect' => $alreadyCorrect,
            'skippedMajorProgram' => $skippedMajorProgram,
            'skippedWouldCreateCycle' => $skippedWouldCycle,
        ];
    }

    /** Walks up from $proposedParentId looking for $unitId — true if moving $unitId under $proposedParentId would create a cycle. */
    private function wouldCreateCycle(int $unitId, int $proposedParentId): bool
    {
        $currentId = $proposedParentId;
        $seen = [];

        while ($currentId !== null) {
            if ($currentId === $unitId) {
                return true;
            }
            if (in_array($currentId, $seen, true)) {
                return false; // an unrelated pre-existing cycle elsewhere — not this change's fault, and not infinite-loop-safe to keep walking.
            }
            $seen[] = $currentId;
            $currentId = AcademicUnit::query()->whereKey($currentId)->value('parent_id');
        }

        return false;
    }

    // ─── Course Sync ────────────────────────────────────────────

    public function pushCourse(int $courseOfferingId, User $admin): MoodleSyncCourse
    {
        /** @var CourseOffering $offering */
        $offering = CourseOffering::query()->with(['course', 'semester.academicSession'])->findOrFail($courseOfferingId);

        // One Moodle course, every session (2026-11-25): a new session's
        // offering uses the Moodle course its course already has, instead of
        // a second Moodle course for the same curriculum course.
        if (! MoodleSyncCourse::query()->where('course_offering_id', $courseOfferingId)->whereNotNull('moodle_course_id')->exists()) {
            $reused = MoodleSyncCourse::reuseFor($offering);
            if ($reused?->moodle_course_id !== null) {
                $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCourse', 'entityId' => $reused->id, 'newValues' => ['courseOfferingId' => $courseOfferingId, 'moodleCourseId' => $reused->moodle_course_id, 'reused' => true]]);

                return $reused;
            }
        }

        // Course placement (2026-10-09): find the term category under this
        // course's own program/department and level first (placementCategoryId()).
        // Only if none exists, fall back to the older rule — the category
        // mirrored by this offering's dated semester (Multi-Structure Portal
        // restructure) — and finally Moodle category 1.
        $categoryId = $this->placementCategoryId($offering);
        if ($categoryId === null) {
            $semesterUnitId = AcademicUnit::query()->where('semester_id', $offering->semester_id)->value('id');
            $categoryId = $semesterUnitId === null ? null : MoodleSyncCategory::query()->where('academic_unit_id', $semesterUnitId)->value('moodle_category_id');
        }

        $shortName = sprintf('%s-%s-%s', $offering->course->code, $offering->semester->academicSession->name, $offering->semester->name);
        $fullName = $offering->course->title;

        $mapping = MoodleSyncCourse::query()->firstOrNew(['course_offering_id' => $courseOfferingId]);
        $old = $mapping->exists ? $mapping->only(['sync_status', 'moodle_course_id', 'sync_error']) : null;
        $mapping->fill([
            'moodle_category_id' => $categoryId,
            'moodle_short_name' => $shortName,
            'moodle_full_name' => $fullName,
            'sync_direction' => 'PUSH',
        ]);

        try {
            // Real incident 2026-09-08: this mapping's own row showed
            // sync_status=SYNCED with moodle_course_id=2, yet Moodle no
            // longer has any course with that id
            // (core_course_get_courses_by_field returned an empty list) -
            // deleted on Moodle's side after this row was created, leaving
            // a stale id nothing ever re-checked. Every enrol_manual_enrol_users
            // call using it then failed with Moodle's generic
            // "Invalid parameter value detected". Same fix as pushUser():
            // look up by a natural unique key (shortname) before creating,
            // so a stale/deleted mapping self-heals on the next push
            // instead of silently staying wrong. core_course_get_courses_by_field
            // returns {courses: [...], warnings: [...]}, not a flat list.
            $existing = $this->api->getCoursesByField('shortname', $shortName);
            $moodleCourseId = $existing['courses'][0]['id'] ?? null;

            if ($moodleCourseId === null) {
                $result = $this->api->createCourses([[
                    'fullname' => $fullName,
                    'shortname' => $shortName,
                    'categoryid' => $categoryId ?? 1,
                ]]);
                $moodleCourseId = $result[0]['id'] ?? null;
                abort_if($moodleCourseId === null, Response::HTTP_BAD_GATEWAY, 'Moodle did not return a course id.');
            }

            $mapping->moodle_course_id = $moodleCourseId;
            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();

            $this->ensureSyncBotEnrolled($moodleCourseId);
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCourse', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['courseOfferingId' => $courseOfferingId, 'status' => $mapping->sync_status, 'moodleCourseId' => $mapping->moodle_course_id, 'syncError' => $mapping->sync_error]]);
        Log::info('Course push attempted', ['courseOfferingId' => $courseOfferingId, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * Which term a dated semester is within its academic session: 1 for the
     * earliest semester by start date, 2 for the next, and so on. This is
     * how a dated Semester ("First Semester 2025/26") is matched to a
     * repeating term category ("1st Semester", academic_units.term_number).
     */
    public function termNumberForSemester(Semester $semester): int
    {
        $ids = Semester::query()->where('academic_session_id', $semester->academic_session_id)->orderBy('start_date')->orderBy('id')->pluck('id')->all();
        $position = array_search($semester->id, $ids, true);

        return $position === false ? 1 : $position + 1;
    }

    /** The reverse of termNumberForSemester(): the Nth semester of a session, or null if it has fewer. */
    public function semesterForTerm(int $academicSessionId, int $termNumber): ?Semester
    {
        return Semester::query()->where('academic_session_id', $academicSessionId)->orderBy('start_date')->orderBy('id')->get()->get($termNumber - 1);
    }

    /**
     * Course placement rule (2026-10-09): which Moodle category a course
     * offering's shell belongs in.
     *
     * Candidates are the term categories for this offering's term (an
     * AcademicUnit with that term_number and a Moodle category). Each is
     * judged by the units above it:
     *  - its LEVEL must be the course's level (when both are known);
     *  - it must sit under a PROGRAM that includes the course (best match),
     *    or under the course's owning DEPARTMENT (next best).
     * The best match wins; ties go to the lowest unit id, so the answer is
     * stable. A General Studies course lands under the General Studies
     * department because that is its owning department; this works the same
     * whether that category is hidden in Moodle or not.
     * Returns null when nothing matches, so pushCourse() falls back.
     */
    private function placementCategoryId(CourseOffering $offering): ?int
    {
        if ($offering->semester === null) {
            return null;
        }

        $course = $offering->course;
        $term = $this->termNumberForSemester($offering->semester);
        $candidates = AcademicUnit::query()->where('term_number', $term)->whereHas('moodleSyncCategory')->with('moodleSyncCategory')->orderBy('id')->get();
        if ($candidates->isEmpty()) {
            return null;
        }

        $units = AcademicUnit::query()->get(['id', 'parent_id', 'level_id', 'program_id', 'department_id'])->keyBy('id');
        $programIds = ProgramCourse::query()->where('course_id', $course->id)->pluck('program_id')->map(fn ($id) => (int) $id)->all();

        $best = null;
        $bestScore = 0;
        foreach ($candidates as $candidate) {
            $levelId = $programId = $departmentId = null;
            $unitId = $candidate->parent_id;
            $hops = 0;
            while ($unitId !== null && isset($units[$unitId]) && $hops++ < 30) {
                $levelId ??= $units[$unitId]->level_id;
                $programId ??= $units[$unitId]->program_id;
                $departmentId ??= $units[$unitId]->department_id;
                $unitId = $units[$unitId]->parent_id;
            }

            if ($course->level_id !== null && $levelId !== null && (int) $levelId !== (int) $course->level_id) {
                continue;
            }

            $score = match (true) {
                $programId !== null && in_array((int) $programId, $programIds, true) => 3,
                $departmentId !== null && (int) $departmentId === (int) $course->owning_department_id => 2,
                default => 0,
            };

            if ($score > $bestScore) {
                [$best, $bestScore] = [$candidate, $score];
            }
        }

        return $best?->moodleSyncCategory?->moodle_category_id;
    }

    /**
     * Fixes the assessments "Access control exception" diagnosed this
     * week: enrols laravel_sync_bot as a course participant (editingteacher
     * by default — config('moodle.sync_bot_role_id')) every time a course
     * is pushed to or pulled from Moodle, since mod_assign_get_assignments
     * and similar mod_* functions need real course ENROLMENT, not just the
     * bot's existing SYSTEM-level role. Deliberately non-fatal: enrolment
     * failing (already enrolled, transient Moodle error, feature not yet
     * configured) never fails the course sync itself.
     */
    private function ensureSyncBotEnrolled(int $moodleCourseId): void
    {
        $botUserId = (int) config('moodle.sync_bot_user_id', 0);   // only an explicitly configured bot is enrolled
        if ($botUserId <= 0) {
            return;
        }

        try {
            $this->api->enrolUsers([[
                'roleid' => (int) (config('moodle.sync_bot_role_id') ?: app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class)->editingTeacher()),
                'userid' => $botUserId,
                'courseid' => $moodleCourseId,
            ]]);
            Log::info('Sync bot enrolled in course', ['moodleCourseId' => $moodleCourseId, 'botUserId' => $botUserId]);
        } catch (Throwable $e) {
            Log::warning('Failed to auto-enrol sync bot in course', ['moodleCourseId' => $moodleCourseId, 'botUserId' => $botUserId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<int, int> $offeringIds
     * @return array{pushed: array<int, MoodleSyncCourse>, errors: array<int, array{offeringId: int, message: string}>}
     */
    public function pushBulkCourses(array $offeringIds, User $admin): array
    {
        $pushed = [];
        $errors = [];

        foreach ($offeringIds as $offeringId) {
            try {
                $pushed[] = $this->pushCourse($offeringId, $admin);
            } catch (Throwable $e) {
                $errors[] = ['offeringId' => $offeringId, 'message' => $e->getMessage()];
            }
        }

        return ['pushed' => $pushed, 'errors' => $errors];
    }

    /**
     * Reads straight from Moodle's own `course` table via MoodleDbReader.
     * Genuinely imports every Moodle course into the portal, matching what
     * moodle_sync_README.md documents ("Pull all courses from Moodle") — a
     * course with no existing MoodleSyncCourse mapping gets a real local
     * Course + CourseOffering auto-created for it (see
     * createLocalOfferingFromMoodle()), not silently skipped, since
     * moodle_sync_courses.course_offering_id is a required/unique/
     * foreign-keyed column with no way to record a Moodle course locally
     * without one.
     */
    public function pullCourses(User $admin): array
    {
        $courses = $this->moodleDb->table('course')->where('id', '!=', 1)->get(); // exclude Moodle's own site course
        // Course groups (2026-11-28): their courses are made by CourseGroupService::sync(), not placed as departmental ones.
        $groupCategoryIds = \App\Modules\Course\Services\CourseGroupService::categoryIds();
        $courses = $courses->reject(fn ($c) => in_array((int) $c->category, $groupCategoryIds, true));

        $created = 0;
        $updated = 0;
        $errors = [];

        foreach ($courses as $course) {
            try {
                if ($this->syncPulledCourse($course)) {
                    $updated++;
                } else {
                    $created++;
                }
            } catch (Throwable $e) {
                $errors[] = ['moodleCourseId' => $course->id, 'message' => $e->getMessage()];
                Log::warning('Failed to sync pulled Moodle course', ['moodleCourseId' => $course->id, 'error' => $e->getMessage()]);
            }
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCourse', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'created' => $created, 'updated' => $updated, 'errors' => count($errors)]]);

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    /**
     * Added 2026-09-17, direct request: a colleague who owns the Moodle
     * install said he didn't create the courses this app pulled in, so
     * this answers "who/when created it, on Moodle's own side" from
     * Moodle's own data — not from anything this app itself recorded,
     * since this app's own records can only prove what THIS app did, not
     * who acted directly in Moodle. Read-only throughout (MoodleDbReader
     * has no write surface at all - see its own docblock), queries
     * Moodle's `course` row directly for its own timecreated/timemodified,
     * plus mdl_logstore_standard_log (Moodle's default, built-in audit
     * log) for any \core\event\course_created entry against this course
     * id, which carries the actual Moodle user id that performed the
     * creation. Degrades to a partial result (never throws) if the
     * logstore table doesn't exist or that specific event was pruned by
     * Moodle's own log retention.
     *
     * @return array{
     *     moodleCourseId: int, found: bool, shortname: ?string, fullname: ?string,
     *     summary: ?string, categoryId: ?int, timeCreated: ?string, timeModified: ?string,
     *     creationLogFound: bool, createdByMoodleUserId: ?int,
     *     createdByUsername: ?string, createdByEmail: ?string, createdAtFromLog: ?string,
     * }
     */
    public function diagnoseCourseCreation(int $moodleCourseId): array
    {
        $course = $this->moodleDb->table('course')->where('id', $moodleCourseId)->first();

        $result = [
            'moodleCourseId' => $moodleCourseId,
            'found' => $course !== null,
            'shortname' => $course->shortname ?? null,
            'fullname' => $course->fullname ?? null,
            'summary' => $course->summary ?? null,
            'categoryId' => isset($course->category) ? (int) $course->category : null,
            'timeCreated' => isset($course->timecreated) ? Carbon::createFromTimestamp((int) $course->timecreated)->toIso8601String() : null,
            'timeModified' => isset($course->timemodified) ? Carbon::createFromTimestamp((int) $course->timemodified)->toIso8601String() : null,
            'creationLogFound' => false,
            'createdByMoodleUserId' => null,
            'createdByUsername' => null,
            'createdByEmail' => null,
            'createdAtFromLog' => null,
        ];

        try {
            $logEntry = $this->moodleDb->table('logstore_standard_log')
                ->where('objecttable', 'course')
                ->where('objectid', $moodleCourseId)
                ->where('action', 'created')
                ->orderBy('timecreated')
                ->first();

            if ($logEntry !== null) {
                $result['creationLogFound'] = true;
                $result['createdByMoodleUserId'] = (int) $logEntry->userid;
                $result['createdAtFromLog'] = Carbon::createFromTimestamp((int) $logEntry->timecreated)->toIso8601String();

                $creator = $this->moodleDb->table('user')->where('id', $logEntry->userid)->first(['username', 'email']);
                $result['createdByUsername'] = $creator->username ?? null;
                $result['createdByEmail'] = $creator->email ?? null;
            }
        } catch (Throwable $e) {
            Log::warning('Could not read Moodle logstore for course creation diagnosis', ['moodleCourseId' => $moodleCourseId, 'error' => $e->getMessage()]);
        }

        return $result;
    }

    /**
     * Updates the mapping for a pulled Moodle course if one already exists,
     * otherwise creates a new local Course/CourseOffering/MoodleSyncCourse
     * for it. Returns true for "updated", false for "created" — matches
     * pullCourses()'s created/updated counters.
     */
    private function syncPulledCourse(object $course): bool
    {
        $existing = MoodleSyncCourse::query()->where('moodle_course_id', $course->id)->first();

        if ($existing !== null) {
            // Bug fixed 2026-09-17: an already-mapped course only ever had
            // last_sync_at/sync_status touched here — its actual Course row
            // (credit_units in particular) was never re-read from Moodle
            // after the first pull, so fixing extractCreditUnitsFromSummary()
            // below would still have left every already-pulled course
            // (e.g. SOC 101/102, both confirmed live to have a real "CU:2"/
            // "CU:3" in their Moodle summary) permanently stuck at 0.
            $existing->update(['last_sync_at' => now(), 'sync_status' => 'SYNCED']);
            $existing->loadMissing('courseOffering.course');
            $existing->courseOffering?->course?->update([
                'credit_units' => $this->extractCreditUnitsFromSummary($course->summary ?? null),
            ]);
            $this->ensureSyncBotEnrolled($course->id);

            return true;
        }

        // A portal course with the same code (ignoring spaces, punctuation
        // and the ESUT prefix) that no LMS course is linked to yet is this
        // course: link it instead of making a second one (2026-11-16).
        $key = \App\Modules\MoodleSync\Support\CourseSync::key((string) ($course->shortname ?? ''));
        if ($key !== '') {
            $linkedCourses = CourseOffering::query()->whereIn('id', MoodleSyncCourse::query()->select('course_offering_id'))->pluck('course_id')->all();
            $match = Course::query()->whereNotIn('id', $linkedCourses)->get(['id', 'code'])
                ->first(fn ($c) => \App\Modules\MoodleSync\Support\CourseSync::key((string) $c->code) === $key);
            if ($match !== null) {
                $this->linkExistingCourse((int) $match->id, (int) $course->id);

                return true;
            }
        }

        $offering = $this->createLocalOfferingFromMoodle($course);

        MoodleSyncCourse::query()->create([
            'course_offering_id' => $offering->id,
            'moodle_course_id' => $course->id,
            'moodle_category_id' => $course->category ?? null,
            'moodle_short_name' => (string) ($course->shortname ?? ''),
            'moodle_full_name' => (string) ($course->fullname ?? ''),
            'sync_status' => 'SYNCED',
            'sync_direction' => 'PULL',
            'last_sync_at' => now(),
        ]);
        $this->ensureSyncBotEnrolled($course->id);
        // Curriculum offerings (2026-11-25): also offered (same Moodle course) in later sessions.
        if ($offering->course !== null) {
            app(\App\Modules\Course\Services\CurriculumOfferingService::class)->generateForCourse($offering->course);
        }

        return false;
    }

    /**
     * Best-effort local Course + CourseOffering for a Moodle course with no
     * existing mapping. Moodle has no concept of courseType, so that gets an
     * honest placeholder ('GENERAL') rather than a guess dressed up as real
     * data. creditUnits is read from the course's own Moodle summary/
     * description (extractCreditUnitsFromSummary() below) when it's there;
     * 0 otherwise — still a visible "an admin needs to fix this" flag for a
     * course whose Moodle summary genuinely has no "CU:" marker in it, not
     * a permanent fallback.
     *
     * Bug fixed 2026-09-17, found live: a part-time student's course
     * registration showed "0 open offerings" despite the program having
     * real courses in Moodle (Category management: Part-Time Programmes >
     * Natural Sciences > B.Sc. Maths And Statistics > 100 Level > First
     * Semester). Root cause was here — level/semester/program used to be
     * guessed (whichever Level sorts lowest in the whole DB, whatever
     * session/semester happens to be "active" platform-wide, no program
     * link at all) instead of resolved from the course's own Moodle
     * category, so an imported course never actually landed in the right
     * place for any student to see it, regardless of which program it was
     * really filed under in Moodle. Category → Program/Level/Semester
     * resolution already exists (moodle_sync_categories.academic_unit_id,
     * populated by the category sync/resolve flow) — resolveCourseCategoryContext()
     * below is the first thing that actually reads it for this purpose.
     */
    private function createLocalOfferingFromMoodle(object $moodleCourse): CourseOffering
    {
        [$context, $session, $semester, $level] = $this->placementForMoodleCourse($moodleCourse);

        $course = Course::query()->create([
            'code' => $this->deriveUniqueCourseCode((string) ($moodleCourse->shortname ?? ('MDL' . $moodleCourse->id))),
            'title' => (string) ($moodleCourse->fullname ?: $moodleCourse->shortname ?: "Moodle course {$moodleCourse->id}"),
            'credit_units' => $this->extractCreditUnitsFromSummary($moodleCourse->summary ?? null),
            'course_type' => 'GENERAL',
            'level_id' => $level->id,
            'owning_department_id' => $context['departmentId'],
            'is_active' => (bool) ($moodleCourse->visible ?? true),
            // Curriculum offerings (2026-11-25): a course under a term category
            // ("1st Semester") is placed in that curriculum semester, so every
            // later session offers it in the same term.
            'curriculum_semester' => $context['termNumber'] ?? ($context['semesterId'] !== null ? $this->termNumberForSemester($semester) : null),
        ]);

        if ($context['programId'] !== null) {
            ProgramCourse::query()->firstOrCreate([
                'program_id' => $context['programId'],
                'course_id' => $course->id,
            ], ['is_required' => true]);
        }

        return CourseOffering::query()->create([
            'course_id' => $course->id,
            'academic_session_id' => $session->id,
            'semester_id' => $semester->id,
            'status' => 'OPEN',
        ]);
    }

    /**
     * Where a Moodle course belongs here: its category context, the active
     * session of its major program, the semester and the level.
     *
     * @return array{0: array<string, ?int>, 1: \App\Models\Academic\AcademicSession, 2: Semester, 3: Level}
     */
    private function placementForMoodleCourse(object $moodleCourse): array
    {
        $context = $this->resolveCourseCategoryContext($moodleCourse->category ?? null);

        // The term of the course's own major program (2026-10-29), not
        // whichever major program's session happens to be active first.
        $majorProgramId = $context['programId'] !== null ? Program::query()->whereKey($context['programId'])->value('major_program_id') : null;
        $session = $this->academic->getActiveSession($majorProgramId !== null ? (int) $majorProgramId : null);

        $semester = $context['semesterId'] !== null ? Semester::query()->find($context['semesterId']) : null;
        // 2026-10-09 — a course under a term category ("1st Semester") goes into
        // that term of the active session, not whichever semester is active.
        if ($semester === null && $context['termNumber'] !== null) {
            $semester = $this->semesterForTerm($session->id, $context['termNumber']);
        }
        $semester ??= $this->academic->getActiveSemester($majorProgramId !== null ? (int) $majorProgramId : null);

        $level = $context['levelId'] !== null ? Level::query()->find($context['levelId']) : null;
        $level ??= Level::query()->orderBy('numeric_value')->first();
        abort_if($level === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No Level exists locally to attach an imported Moodle course to.');

        return [$context, $session, $semester, $level];
    }

    /**
     * Links an existing portal course to a Moodle course (Courses vs LMS,
     * 2026-11-16): its offering in the course's LMS term (made when
     * missing) becomes the linked offering, so no second course is made.
     */
    public function linkExistingCourse(int $courseId, int $moodleCourseId): MoodleSyncCourse
    {
        $moodleCourse = $this->moodleDb->table('course')->where('id', $moodleCourseId)->first();
        abort_if($moodleCourse === null, Response::HTTP_NOT_FOUND, "LMS course $moodleCourseId not found.");
        $course = Course::query()->findOrFail($courseId);
        // One Moodle course serves every session of ONE portal course (2026-11-25).
        $linkedCourseIds = CourseOffering::query()->whereIn('id', MoodleSyncCourse::offeringIdsFor($moodleCourseId))->pluck('course_id')->unique();
        abort_if($linkedCourseIds->isNotEmpty(), Response::HTTP_CONFLICT, "LMS course $moodleCourseId is already linked to a portal course.");

        [$context, $session, $semester] = $this->placementForMoodleCourse($moodleCourse);
        $offering = CourseOffering::query()->where('course_id', $course->id)->where('semester_id', $semester->id)->first()
            ?? CourseOffering::query()->create([
                'course_id' => $course->id,
                'academic_session_id' => $session->id,
                'semester_id' => $semester->id,
                'status' => 'OPEN',
            ]);
        abort_if(MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->exists(), Response::HTTP_CONFLICT, "The portal offering #{$offering->id} is already linked to another LMS course.");
        if ($context['programId'] !== null) {
            ProgramCourse::query()->firstOrCreate(['program_id' => $context['programId'], 'course_id' => $course->id], ['is_required' => true]);
        }

        $link = MoodleSyncCourse::query()->create([
            'course_offering_id' => $offering->id,
            'moodle_course_id' => $moodleCourse->id,
            'moodle_category_id' => $moodleCourse->category ?? null,
            'moodle_short_name' => (string) ($moodleCourse->shortname ?? ''),
            'moodle_full_name' => (string) ($moodleCourse->fullname ?? ''),
            'sync_status' => 'SYNCED',
            'sync_direction' => 'PULL',
            'last_sync_at' => now(),
        ]);
        $this->ensureSyncBotEnrolled($moodleCourse->id);

        return $link;
    }

    /** "CU:3" in a Moodle course summary, else 0 (the rule pulls use). */
    public function creditUnitsFromSummary(?string $summary): int
    {
        return $this->extractCreditUnitsFromSummary($summary);
    }

    /**
     * Added 2026-09-17, direct request: "For every course pulled from
     * moodle, check the description, look for a text that starts with CU:
     * and then ends with a number. The number there is the units for
     * course." Confirmed live against real Moodle summaries before writing
     * this: SOC 101's is clean ("<p>CU:2</p>..."), SOC 102's has "CU:3"
     * buried inside a large block of pasted HTML (looks like an AI chat
     * export) — strip_tags() first so both plain and HTML-wrapped summaries
     * match the same way, "CU:" with or without a space before the digits,
     * case-insensitive since nothing guarantees an editor always types it
     * the same way twice. Every other pulled course's summary is
     * completely empty (confirmed live, all 10 checked) — 0 for those is a
     * real "nothing to parse" result, not a bug in this method.
     */
    private function extractCreditUnitsFromSummary(?string $summary): int
    {
        if ($summary === null || $summary === '') {
            return 0;
        }

        $plain = strip_tags($summary);

        return preg_match('/CU:\s*(\d+)/i', $plain, $matches) === 1 ? (int) $matches[1] : 0;
    }

    /**
     * Walks a Moodle course's category up through its ancestors (via
     * moodle_sync_categories.parent_moodle_category_id, which mirrors
     * Moodle's own category tree exactly — populated by the category
     * sync/resolve flow, CategorySyncController) collecting whichever
     * Program/Level/Semester/Department/Faculty/MajorProgram mirror node
     * each ancestor resolves to in academic_units. Each AcademicUnit is a
     * "mirror node" for exactly one of these (see AcademicUnit's own
     * docblock), so a leaf category like "First Semester" only carries the
     * semester — its Level, Program, and MajorProgram ancestors have to be
     * collected separately, one per level of the category tree, same as
     * an admin reads the nesting in Moodle's own category browser.
     * Stops at 20 hops as a defensive guard against a cyclic
     * parent_moodle_category_id (would otherwise loop forever); no real
     * Moodle category tree is anywhere near that deep.
     */
    public function resolveCourseCategoryContext(?int $moodleCategoryId): array
    {
        $context = [
            'programId' => null,
            'levelId' => null,
            'semesterId' => null,
            'departmentId' => null,
            'facultyId' => null,
            'majorProgramId' => null,
            // 2026-10-09 — a term category ("1st Semester") carries a term
            // number, not a dated semester; the caller picks the semester.
            'termNumber' => null,
        ];

        $categoryId = $moodleCategoryId;
        $hops = 0;

        while ($categoryId !== null && $hops++ < 20) {
            $category = MoodleSyncCategory::query()->where('moodle_category_id', $categoryId)->with('academicUnit')->first();
            if ($category === null) {
                break;
            }

            $unit = $category->academicUnit;
            if ($unit !== null) {
                $context['programId'] ??= $unit->program_id;
                $context['levelId'] ??= $unit->level_id;
                $context['semesterId'] ??= $unit->semester_id;
                $context['departmentId'] ??= $unit->department_id;
                $context['facultyId'] ??= $unit->faculty_id;
                $context['majorProgramId'] ??= $unit->major_program_id;
                $context['termNumber'] ??= $unit->term_number;
            }

            $categoryId = $category->parent_moodle_category_id;
        }

        return $context;
    }

    /** Sanitizes a Moodle shortname into courses.code's varchar(15)/unique constraint, deduping with a numeric suffix on collision. */
    private function deriveUniqueCourseCode(string $shortname): string
    {
        // The LMS short name as it is ("ESUT-CSC 112") when it fits and is
        // free (2026-11-16): the LMS is the source of truth for course
        // codes, and stripping punctuation made "ESUTCSC112" next to the
        // migration's "ESUT-CSC 112" - two courses for one LMS course.
        $asIs = strtoupper(trim((string) preg_replace('/\s+/', ' ', $shortname)));
        if ($asIs !== '' && strlen($asIs) <= 15 && ! Course::query()->where('code', $asIs)->exists()) {
            return $asIs;
        }

        $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $shortname) ?: '') ?: 'MDL';
        $base = substr($base, 0, 12);

        $code = $base;
        $suffix = 1;
        while (Course::query()->where('code', $code)->exists()) {
            $suffix++;
            $code = substr($base, 0, 15 - strlen((string) $suffix)) . $suffix;
        }

        return $code;
    }

    /** Filters the same `course` table down to one row, rather than a separate lookup mechanism. */
    public function pullCourse(int $moodleCourseId, User $admin): array
    {
        $match = $this->moodleDb->table('course')->where('id', $moodleCourseId)->first();

        if ($match === null) {
            return ['created' => 0, 'updated' => 0, 'error' => "Moodle course {$moodleCourseId} not found."];
        }

        try {
            $wasUpdate = $this->syncPulledCourse($match);
        } catch (Throwable $e) {
            Log::warning('Failed to sync pulled Moodle course', ['moodleCourseId' => $moodleCourseId, 'error' => $e->getMessage()]);

            return ['created' => 0, 'updated' => 0, 'error' => $e->getMessage()];
        }

        $created = $wasUpdate ? 0 : 1;
        $updated = $wasUpdate ? 1 : 0;

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCourse', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'moodleCourseId' => $moodleCourseId, 'created' => $created, 'updated' => $updated]]);

        return ['created' => $created, 'updated' => $updated];
    }

    // ─── User Sync ──────────────────────────────────────────────

    public function pushUser(int $userId, User $admin): MoodleSyncUser
    {
        /** @var User $user */
        $user = User::query()->with(['lecturer', 'staff', 'student'])->findOrFail($userId);

        $role = match (true) {
            $user->lecturer !== null => 'editingteacher',
            $user->staff !== null => 'manager',
            $user->student !== null => 'student',
            default => 'manager',
        };

        $mapping = MoodleSyncUser::query()->firstOrNew(['user_id' => $userId]);
        $old = $mapping->exists ? $mapping->only(['sync_status', 'moodle_user_id', 'sync_error']) : null;
        $mapping->fill(['moodle_role' => $role, 'sync_direction' => 'PUSH']);

        try {
            $username = $user->username ?: Str::before($user->email, '@');

            // Multi-Structure Portal restructure, README.md / SSO course
            // launch. This Moodle instance's auth_userkey plugin is
            // configured with Mapping field = "ID number" (confirmed via
            // the plugin's own settings screen), meaning
            // generate_key.php's `user` param must match the Moodle
            // user's idnumber field - NOT the numeric Moodle user id
            // MoodleSsoService::mintLoginKey() was sending before. Portal
            // User.id is stable and unique, so it's used as idnumber both
            // here (at creation) and in mintLoginKey() (at launch time) -
            // they must always agree.
            $idNumber = (string) $userId;

            // pushUser() unconditionally called
            // core_user_create_users on every invocation, even for a user
            // already successfully created in an earlier call - Moodle
            // correctly rejects creating a second account with the same
            // email/username, which then overwrote a genuinely-synced
            // mapping with sync_status=FAILED (moodle_user_id from the
            // first success stayed on the row, undisturbed, the whole
            // time - confirmed the account was real and usable via
            // core_user_get_users_by_field). Checking for an existing
            // Moodle user by email first makes this idempotent: a retry
            // (webhook retry, admin re-sync, etc.) reconciles instead of
            // failing.
            $existing = $this->api->getUsersByField('email', [$user->email]);
            $moodleUserId = $existing[0]['id'] ?? null;

            if ($moodleUserId === null) {
                $result = $this->api->createUsers([[
                    'username' => Str::lower($username),
                    'firstname' => $user->first_name,
                    'lastname' => $user->last_name,
                    'email' => $user->email,
                    'password' => Str::password(16),
                    'idnumber' => $idNumber,
                ]]);
                $moodleUserId = $result[0]['id'] ?? null;
                abort_if($moodleUserId === null, Response::HTTP_BAD_GATEWAY, 'Moodle did not return a user id.');
            } elseif (($existing[0]['idnumber'] ?? null) !== $idNumber) {
                // Self-healing: an account created before this fix (or by
                // any other path) won't have the right idnumber yet -
                // every pushUser() call from here on corrects it, so
                // nothing needs a separate one-off backfill.
                $this->api->updateUsers([['id' => $moodleUserId, 'idnumber' => $idNumber]]);
            }

            $mapping->moodle_user_id = $moodleUserId;
            $mapping->moodle_username = Str::lower($username);
            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncUser', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['userId' => $userId, 'role' => $role, 'status' => $mapping->sync_status, 'moodleUserId' => $mapping->moodle_user_id, 'syncError' => $mapping->sync_error]]);
        Log::info('User push attempted', ['userId' => $userId, 'role' => $role, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * @param array<int, int> $userIds
     */
    public function pushBulkUsers(array $userIds, User $admin): array
    {
        $pushed = [];
        $errors = [];

        foreach ($userIds as $userId) {
            try {
                $pushed[] = $this->pushUser($userId, $admin);
            } catch (Throwable $e) {
                $errors[] = ['userId' => $userId, 'message' => $e->getMessage()];
            }
        }

        return ['pushed' => $pushed, 'errors' => $errors];
    }

    private const ALLOWED_MOODLE_ROLES = ['student', 'editingteacher', 'teacher', 'manager'];

    /**
     * What the last pull did for editingteachers (tutor role / profile).
     *
     * @var array{roleAdded: int, profileCreated: int, problems: list<string>}
     */
    private array $tutorReport = ['roleAdded' => 0, 'profileCreated' => 0, 'problems' => []];

    /**
     * Reads straight from Moodle's own `user`/`role_assignments`/`role`
     * tables via MoodleDbReader instead of core_user_get_users. Unlike
     * pullCourses(), this does NOT auto-create a portal User for an
     * unmatched Moodle user — a real login account needs a role/password
     * decision an importer shouldn't guess at, so matching stays strictly
     * by email against an EXISTING portal User, same rule as the previous
     * API-based implementation.
     *
     * moodle_sync_UI_README.md gap report §5 — `skipped` used to be a bare
     * count; now returns `skippedUsers` (full detail + a `reason` per
     * record, superset of `unmatched`) alongside it, and `unmatched`
     * entries carry `firstName`/`lastName` from Moodle's own record
     * instead of just username/email. The sync bot's own Moodle account
     * (config('moodle.sync_bot_user_id')) is excluded entirely from
     * matched/skipped/unmatched — it's this app's own service account,
     * not a real person who could ever need a portal login.
     */
    public function pullUsers(User $admin): array
    {
        $moodleUsers = $this->moodleDb->table('user')
            ->where('deleted', 0)
            ->where('suspended', 0)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'username', 'email', 'firstname', 'lastname']);

        $roleByMoodleUserId = $this->fetchAllowedRolesByMoodleUserId($moodleUsers->pluck('id'));
        // Emails match whatever their letter case (2026-11-12: Moodle had
        // "Johnchinedu747@yahoo.com", the portal "johnchinedu747@yahoo.com").
        $portalUsersByEmail = $this->portalUsersByEmail($moodleUsers->pluck('email'));
        $systemIds = array_flip($this->systemMoodleUserIds());

        $matched = 0;
        $skippedUsers = [];
        $unmatched = [];
        $linkedMoodleIds = MoodleSyncUser::query()->pluck('moodle_user_id')->map(fn ($id) => (int) $id)->flip();
        $explainer = new MoodleUserSkip($moodleUsers);
        $this->tutorReport = ['roleAdded' => 0, 'profileCreated' => 0, 'problems' => []];
        $notLinked = [];

        foreach ($moodleUsers as $moodleUser) {
            if (isset($systemIds[(int) $moodleUser->id])) {
                continue;   // the LMS guest account and the portal's sync bot
            }

            if ($this->syncPulledUser($moodleUser, $roleByMoodleUserId, $portalUsersByEmail)) {
                $matched++;
                continue;
            }
            // Linked by hand earlier (LINK action, 2026-11-13: no course yet,
            // or a different email in the portal): already matched.
            if ($linkedMoodleIds->has((int) $moodleUser->id)) {
                $matched++;
                continue;
            }
            // A tutor or staff member in the portal whose LMS account (same
            // email) has no course yet (2026-11-13: a TUTOR row stayed in the
            // list): it is theirs, so link it.
            if ($this->linkStaffWithoutCourse($moodleUser, $roleByMoodleUserId, $portalUsersByEmail)) {
                $matched++;
                continue;
            }
            $notLinked[] = $moodleUser;
        }

        // Where each one's records live, admission, payments, account state.
        $profiles = new MoodleUserProfile($notLinked);
        foreach ($notLinked as $moodleUser) {
            $moodleRole = $roleByMoodleUserId->get($moodleUser->id);
            // reason + reasonCode + fix + fixLink/fixLabel (see MoodleUserSkip),
            // plus the profile.
            $why = $explainer->explain($moodleUser, $moodleRole) + ['profile' => $profiles->for($moodleUser, $moodleRole)];
            $skippedUsers[] = [
                'moodleUserId' => $moodleUser->id,
                'username' => $moodleUser->username,
                'email' => $moodleUser->email,
                'moodleRole' => $moodleRole,
                'firstName' => $moodleUser->firstname ?: null,
                'lastName' => $moodleUser->lastname ?: null,
            ] + $why;

            if ($moodleRole !== null) {
                $unmatched[] = $this->describeUnmatchedUser($moodleUser, $moodleRole) + $why;
            }
        }

        $skipped = count($skippedUsers);
        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncUser', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'matched' => $matched, 'skipped' => $skipped]]);

        return ['matched' => $matched, 'skipped' => $skipped, 'skippedUsers' => $skippedUsers, 'unmatched' => $unmatched, 'tutors' => $this->tutorReport];
    }

    /**
     * The actionable subset of a skip: a real person with a valid Moodle
     * role and no matching portal account yet. Callers are expected to
     * have already excluded the sync bot's own account (pullUsers()) or
     * to check for it themselves (previewUnmatchedUsers() below).
     *
     * @return array{moodleUserId: int, username: string, email: string, moodleRole: string, firstName: string|null, lastName: string|null}
     */
    private function describeUnmatchedUser(object $moodleUser, string $moodleRole): array
    {
        return [
            'moodleUserId' => $moodleUser->id,
            'username' => $moodleUser->username,
            'email' => $moodleUser->email,
            'moodleRole' => $moodleRole,
            'firstName' => $moodleUser->firstname ?: null,
            'lastName' => $moodleUser->lastname ?: null,
        ];
    }

    /**
     * GET /moodle-sync/users/unmatched — the same actionable list
     * pullUsers() computes, without the upsert side effects, so an admin
     * can check "who still needs a portal account" without re-triggering a
     * full pull each time.
     *
     * @return array<int, array{moodleUserId: int, username: string, email: string, moodleRole: string, firstName: string|null, lastName: string|null}>
     */
    public function previewUnmatchedUsers(): array
    {
        $moodleUsers = $this->moodleDb->table('user')
            ->where('deleted', 0)
            ->where('suspended', 0)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'username', 'email', 'firstname', 'lastname']);

        $roleByMoodleUserId = $this->fetchAllowedRolesByMoodleUserId($moodleUsers->pluck('id'));
        $existingEmails = $this->portalUsersByEmail($moodleUsers->pluck('email'));
        $systemIds = array_flip($this->systemMoodleUserIds());

        $unmatched = [];
        $explainer = new MoodleUserSkip($moodleUsers);
        $linkedMoodleIds = MoodleSyncUser::query()->pluck('moodle_user_id')->map(fn ($id) => (int) $id)->flip();
        foreach ($moodleUsers as $moodleUser) {
            if ($existingEmails->has(strtolower(trim((string) $moodleUser->email))) || $linkedMoodleIds->has((int) $moodleUser->id)) {
                continue;
            }

            if (isset($systemIds[(int) $moodleUser->id])) {
                continue;   // the LMS guest account and the portal's sync bot
            }

            $moodleRole = $roleByMoodleUserId->get($moodleUser->id);
            if ($moodleRole === null) {
                continue;
            }

            $unmatched[] = [$moodleUser, $moodleRole];
        }

        $profiles = new MoodleUserProfile(array_column($unmatched, 0));

        return array_map(fn ($pair) => $this->describeUnmatchedUser($pair[0], $pair[1])
            + $explainer->explain($pair[0], $pair[1])
            + ['profile' => $profiles->for($pair[0], $pair[1])], $unmatched);
    }

    /**
     * POST /moodle-sync/users/create-tutors — portal tutor accounts for
     * Moodle editingteachers who have none (2026-11-12). Only on an admin's
     * request: it creates logins. See MoodleTutors::create().
     *
     * @param  list<int>|null  $moodleUserIds  null = every unmatched editingteacher
     * @return array{created: list<array{moodleUserId: int, userId: int, email: string}>, skipped: list<array{moodleUserId: int, email: string, reason: string}>}
     */
    public function createTutorsFromMoodle(?array $moodleUserIds, User $admin): array
    {
        $candidates = collect($this->previewUnmatchedUsers())
            ->filter(fn ($u) => $u['moodleRole'] === 'editingteacher')
            ->when($moodleUserIds !== null, fn ($c) => $c->whereIn('moodleUserId', $moodleUserIds));
        $rows = $this->moodleDb->table('user')->whereIn('id', $candidates->pluck('moodleUserId'))->get(['id', 'username', 'email', 'firstname', 'lastname']);

        $created = [];
        $skipped = [];
        foreach ($rows as $row) {
            try {
                $result = MoodleTutors::create($row);
            } catch (Throwable $e) {
                $result = ['userId' => null, 'problem' => $e->getMessage()];
            }
            if ($result['userId'] !== null) {
                $created[] = ['moodleUserId' => (int) $row->id, 'userId' => $result['userId'], 'email' => (string) $row->email];
            } else {
                $skipped[] = ['moodleUserId' => (int) $row->id, 'email' => (string) $row->email, 'reason' => (string) $result['problem']];
            }
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'MoodleTutorAccounts', 'entityId' => 0, 'newValues' => ['created' => $created, 'skipped' => $skipped]]);
        Log::info('Tutor accounts created from Moodle', ['created' => count($created), 'skipped' => count($skipped)]);

        return ['created' => $created, 'skipped' => $skipped];
    }

    private ?int $syncBotId = null;

    /**
     * The LMS account the portal syncs as: MOODLE_SYNC_BOT_USER_ID, or else
     * the owner of the web-service token (2026-11-13: the setting was not
     * on the server, so the bot showed up as a skipped user).
     */
    public function syncBotUserId(): int
    {
        if ($this->syncBotId !== null) {
            return $this->syncBotId;
        }
        $id = (int) config('moodle.sync_bot_user_id', 0);
        if ($id <= 0 && ($token = (string) config('moodle.api_token')) !== '') {
            try {
                $id = (int) $this->moodleDb->table('external_tokens')->where('token', $token)->value('userid');
            } catch (Throwable) {
                $id = 0;
            }
        }

        return $this->syncBotId = $id;
    }

    /**
     * LMS accounts that are never portal users: the guest account and the
     * sync bot. Left out of the skipped/unmatched lists.
     *
     * @return list<int>
     */
    public function systemMoodleUserIds(): array
    {
        $ids = [];
        if (($bot = $this->syncBotUserId()) > 0) {
            $ids[] = $bot;
        }
        try {
            $guest = (int) $this->moodleDb->table('config')->where('name', 'siteguest')->value('value');
            $ids[] = $guest > 0 ? $guest : (int) $this->moodleDb->table('user')->where('username', 'guest')->value('id');
        } catch (Throwable) {
            $ids[] = 1;   // Moodle's default guest id
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * POST /moodle-sync/users/actions — the Action column of an uploaded
     * skipped/unmatched sheet (2026-11-13). See MoodleUserActions.
     *
     * @param  list<array{moodleUserId: int, action: ?string, portalEmail?: ?string}>  $rows
     */
    public function applyUserActions(array $rows, bool $apply, User $admin): array
    {
        $ids = collect($rows)->pluck('moodleUserId')->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $moodleUsers = collect();
        foreach ($ids->chunk(500) as $chunk) {
            $moodleUsers = $moodleUsers->merge($this->moodleDb->table('user')->where('deleted', 0)->whereIn('id', $chunk->all())
                ->get(['id', 'username', 'email', 'firstname', 'lastname']));
        }
        $moodleUsers = $moodleUsers->keyBy(fn ($u) => (int) $u->id);
        $roles = $this->fetchAllowedRolesByMoodleUserId($moodleUsers->keys());

        // Never deleted from a sheet: guest (1), the first admin (2), every
        // LMS site administrator, the sync bot, and configured ids.
        $protected = array_merge([1, 2], array_map('intval', (array) config('instance_reset.moodle_protected_user_ids', [])));
        $protected = array_merge($protected, $this->systemMoodleUserIds());
        try {
            $siteAdmins = (string) $this->moodleDb->table('config')->where('name', 'siteadmins')->value('value');
            $protected = array_merge($protected, array_map('intval', array_filter(explode(',', $siteAdmins))));
        } catch (Throwable) {
            // Unreadable: the fixed ids above still apply.
        }
        $deleteFromLms = function (int $moodleUserId): ?string {
            try {
                $this->api->deleteUsers([$moodleUserId]);
                Log::info('LMS user deleted from an actions sheet', ['moodleUserId' => $moodleUserId]);

                return null;
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        };

        $result = MoodleUserActions::run($rows, $moodleUsers, $roles, $apply, $admin, array_values(array_unique($protected)), $deleteFromLms);
        if ($apply) {
            $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleUserActions', 'entityId' => 0, 'newValues' => ['summary' => $result['summary'], 'migrationRun' => $result['migrationRun']['id'] ?? null]]);
        }

        return $result;
    }

    /**
     * Batched role lookup — Moodle's core_user_get_users web service
     * conveniently flattens role assignments per-user; the real schema
     * needs role_assignments joined to role. Done as two plain queries +
     * an in-PHP map instead of a raw join, to avoid re-prefixing bugs (see
     * the grade-pull rewrite's history). contextlevel isn't filtered —
     * this only cares whether a user holds one of the allowed shortnames
     * ANYWHERE, matching the previous implementation's "first assignment
     * with an allowed shortname wins" logic.
     *
     * @return \Illuminate\Support\Collection<int, string> role shortname keyed by Moodle user id
     */
    private function fetchAllowedRolesByMoodleUserId(iterable $moodleUserIds): \Illuminate\Support\Collection
    {
        $allowedRoleIdToShortname = $this->moodleDb->table('role')->whereIn('shortname', self::ALLOWED_MOODLE_ROLES)->pluck('shortname', 'id');
        if ($allowedRoleIdToShortname->isEmpty()) {
            return collect();
        }

        // Someone with several roles (a tutor who is also enrolled as a student
        // somewhere) is recorded by the strongest: editingteacher first, so
        // tutors always become tutors in the portal (2026-11-12).
        $priority = array_flip(['editingteacher', 'teacher', 'manager', 'student']);

        return $this->moodleDb->table('role_assignments')
            ->whereIn('userid', collect($moodleUserIds)->values())
            ->whereIn('roleid', $allowedRoleIdToShortname->keys())
            ->get(['userid', 'roleid'])
            ->map(fn($a) => ['userid' => $a->userid, 'role' => $allowedRoleIdToShortname->get($a->roleid)])
            ->sortBy(fn($a) => $priority[$a['role']] ?? 99)
            ->unique('userid')
            ->mapWithKeys(fn($a) => [$a['userid'] => $a['role']]);
    }

    /**
     * Portal users keyed by lower-cased, trimmed email, so a Moodle email
     * that differs only in letter case still matches.
     *
     * @param  iterable<string>  $emails
     * @return \Illuminate\Support\Collection<string, User>
     */
    private function portalUsersByEmail(iterable $emails): \Illuminate\Support\Collection
    {
        $wanted = collect($emails)->map(fn ($e) => strtolower(trim((string) $e)))->filter()->unique()->values();
        $found = collect();
        foreach ($wanted->chunk(500) as $chunk) {
            $found = $found->merge(User::query()->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk->all())->get());
        }

        return $found->keyBy(fn (User $u) => strtolower(trim((string) $u->email)));
    }

    /**
     * Matches a single pulled Moodle user (real `user` table row) against
     * its resolved role and an existing portal user by email, upserting
     * the mapping on success. Factored out of pullUsers() so pullUser()
     * below can reuse the exact same logic against just one fetched
     * record. README "Role filtering" — only
     * student/editingteacher/teacher/manager are synced; anything without
     * an allowed role or a portal match is skipped.
     *
     * @param \Illuminate\Support\Collection<int, string> $roleByMoodleUserId
     * @param \Illuminate\Support\Collection<string, User> $portalUsersByEmail
     */
    private function syncPulledUser(object $moodleUser, \Illuminate\Support\Collection $roleByMoodleUserId, \Illuminate\Support\Collection $portalUsersByEmail): bool
    {
        $moodleRole = $roleByMoodleUserId->get($moodleUser->id);
        if ($moodleRole === null) {
            return false; // No allowed role (student/editingteacher/teacher/manager) found for this Moodle user.
        }

        $portalUser = $portalUsersByEmail->get(strtolower(trim((string) $moodleUser->email)));
        if ($portalUser === null) {
            return false; // No email match to an existing portal user — creating a full User record needs a role/password decision left to admin, not guessed here.
        }

        MoodleSyncUser::query()->updateOrCreate(
            ['user_id' => $portalUser->id],
            [
                'moodle_user_id' => $moodleUser->id,
                'moodle_username' => $moodleUser->username ?: $moodleUser->email,
                'moodle_role' => $moodleRole,
                'sync_status' => 'SYNCED',
                'sync_direction' => 'PULL',
                'last_sync_at' => now(),
            ]
        );

        // A Moodle editingteacher is a tutor in the portal.
        if ($moodleRole === 'editingteacher') {
            $t = MoodleTutors::ensure($portalUser, (int) $moodleUser->id);
            $this->tutorReport['roleAdded'] += $t['roleAdded'] ? 1 : 0;
            $this->tutorReport['profileCreated'] += $t['profileCreated'] ? 1 : 0;
            if ($t['problem'] !== null) {
                $this->tutorReport['problems'][] = "{$portalUser->email}: {$t['problem']}";
            }
        }

        return true;
    }

    private function linkStaffWithoutCourse(object $moodleUser, \Illuminate\Support\Collection $roleByMoodleUserId, \Illuminate\Support\Collection $portalUsersByEmail): bool
    {
        if ($roleByMoodleUserId->get($moodleUser->id) !== null) {
            return false;
        }
        $portalUser = $portalUsersByEmail->get(strtolower(trim((string) $moodleUser->email)));
        if ($portalUser === null || $portalUser->deleted_at !== null) {
            return false;
        }
        $roles = $portalUser->roles()->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();
        $role = match (true) {
            in_array('tutor', $roles, true) => 'editingteacher',
            array_intersect($roles, ['staff', 'admin', 'super_admin', 'hod', 'dean']) !== [] => 'manager',
            default => null,
        };
        if ($role === null) {
            return false;
        }
        $result = MoodleUserActions::linkIds((int) $portalUser->id, (int) $moodleUser->id, (string) ($moodleUser->username ?: $moodleUser->email), $role);

        return ! str_starts_with($result, 'not linked');
    }

    /** Filters the same `user` table down to one row, rather than a separate lookup mechanism. */
    public function pullUser(int $moodleUserId, User $admin): array
    {
        $match = $this->moodleDb->table('user')->where('id', $moodleUserId)->first(['id', 'username', 'email']);

        if ($match === null || empty($match->email)) {
            return ['matched' => 0, 'skipped' => 0, 'error' => "Moodle user {$moodleUserId} not found."];
        }

        $roleByMoodleUserId = $this->fetchAllowedRolesByMoodleUserId([$moodleUserId]);
        $portalUsersByEmail = $this->portalUsersByEmail([$match->email]);

        $wasMatched = $this->syncPulledUser($match, $roleByMoodleUserId, $portalUsersByEmail);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncUser', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'moodleUserId' => $moodleUserId, 'matched' => $wasMatched]]);
        Log::info('User pulled', ['moodleUserId' => $moodleUserId, 'matched' => $wasMatched]);

        return ['matched' => $wasMatched ? 1 : 0, 'skipped' => $wasMatched ? 0 : 1];
    }

    // ─── Enrollment Sync ────────────────────────────────────────

    public function pushEnrollment(int $enrollmentId, User $admin): MoodleSyncEnrollment
    {
        /** @var StudentEnrollment $enrollment */
        $enrollment = StudentEnrollment::query()->with('student.user')->findOrFail($enrollmentId);

        $syncUser = MoodleSyncUser::query()->where('user_id', $enrollment->student->user_id)->first();
        abort_if($syncUser === null, Response::HTTP_BAD_REQUEST, 'Student has not been synced to Moodle yet.');

        $syncCourse = MoodleSyncCourse::query()->where('course_offering_id', $enrollment->offering_id)->first();
        $syncCourse ??= $this->pushCourse($enrollment->offering_id, $admin);

        $mapping = MoodleSyncEnrollment::query()->firstOrNew(['enrollment_id' => $enrollmentId]);

        // Idempotency guard added 2026-09-27, found live: this method has no
        // caller-side deduplication by design — onTuitionVerified() and
        // promoteApplicantToStudent() are BOTH deliberately re-runnable (the
        // latter's own docblock: "a second call... falls through to the
        // Moodle sync" to backfill a student promoted before a fix shipped),
        // so a student whose admission-completion/tuition-verification path
        // fires more than once (e.g. repeated payment verification calls
        // during gateway testing) had every one of their enrolled courses
        // re-pushed to Moodle's enrol_users on every single firing. Moodle's
        // own course-welcome notification appears to re-send on a repeat
        // enrol_users call even for an already-enrolled user, which is what
        // produced dozens of duplicate "Welcome to <course>" emails for one
        // real account. An enrollment already SYNCED to the SAME Moodle
        // course needs no further action — skip the API call entirely.
        if ($mapping->exists && $mapping->sync_status === 'SYNCED' && $mapping->moodle_sync_course_id === $syncCourse->id) {
            return $mapping;
        }

        $old = $mapping->exists ? $mapping->only(['sync_status', 'sync_error']) : null;
        $mapping->fill([
            'moodle_sync_user_id' => $syncUser->id,
            'moodle_sync_course_id' => $syncCourse->id,
            'sync_direction' => 'PUSH',
        ]);

        try {
            abort_if($syncCourse->sync_status !== 'SYNCED', Response::HTTP_BAD_GATEWAY, 'Course is not synced to Moodle.');

            $this->api->enrolUsers([[
                'roleid' => app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class)->student(), // looked up in Moodle (2026-11-25), not a fixed 5
                'userid' => $syncUser->moodle_user_id,
                'courseid' => $syncCourse->moodle_course_id,
            ]]);

            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncEnrollment', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['enrollmentId' => $enrollmentId, 'status' => $mapping->sync_status, 'syncError' => $mapping->sync_error]]);
        Log::info('Enrollment push attempted', ['enrollmentId' => $enrollmentId, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * Makes sure Moodle has every course this student is enrolled in on the
     * portal (2026-11-19: a student reached Moodle from the portal and "My
     * courses" was empty - enrolments made while auto-sync was off, or whose
     * push failed, were never sent). Their Moodle account first if missing,
     * then each enrolment not yet SYNCED. Never throws; returns what it did.
     *
     * @return array{pushed: int, errors: list<string>}
     */
    public function ensureStudentInMoodle(\App\Models\User\Student $student): array
    {
        $student->loadMissing('user');
        $actor = $student->user;
        $errors = [];
        if (! MoodleSyncUser::query()->where('user_id', $student->user_id)->whereNotNull('moodle_user_id')->exists()) {
            try {
                $this->pushUser($student->user_id, $actor);
            } catch (Throwable $e) {
                return ['pushed' => 0, 'errors' => ['account: ' . $e->getMessage()]];
            }
        }
        $pending = StudentEnrollment::query()->where('student_id', $student->id)->where('status', 'ENROLLED')
            // History built from the curriculum (2026-11-29) is never sent to Moodle.
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'HISTORY'))
            ->where(fn ($q) => $q->whereDoesntHave('moodleSyncEnrollment')
                ->orWhereHas('moodleSyncEnrollment', fn ($m) => $m->where('sync_status', '!=', 'SYNCED')))
            ->pluck('id');
        $pushed = 0;
        foreach ($pending as $id) {
            try {
                $mapping = $this->pushEnrollment($id, $actor);
                if ($mapping->sync_status === 'SYNCED') {
                    $pushed++;
                } else {
                    $errors[] = "enrolment $id: " . ($mapping->sync_error ?? 'Moodle did not accept the enrolment.');
                }
            } catch (Throwable $e) {
                $errors[] = "enrolment $id: " . $e->getMessage();
            }
        }
        if ($errors !== []) {
            Log::warning('Student Moodle enrolment self-heal had errors', ['studentId' => $student->id, 'errors' => $errors]);
        }

        return ['pushed' => $pushed, 'errors' => $errors];
    }

    public function pushAllPendingEnrollments(User $admin): array
    {
        // Never pushed, or pushed and failed (2026-11-19: a failed push was
        // never retried, so the student stayed missing from the course).
        $pending = StudentEnrollment::query()
            ->where('status', 'ENROLLED')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'HISTORY'))
            ->where(fn ($q) => $q->whereDoesntHave('moodleSyncEnrollment')
                ->orWhereHas('moodleSyncEnrollment', fn ($m) => $m->where('sync_status', '!=', 'SYNCED')))
            ->pluck('id');

        $pushed = 0;
        $errors = [];

        foreach ($pending as $enrollmentId) {
            try {
                // 2026-11-25: a push Moodle refuses is saved FAILED without
                // throwing; it used to be counted as pushed ("10 pushed",
                // none enrolled). Only what Moodle accepted counts now.
                $mapping = $this->pushEnrollment($enrollmentId, $admin);
                if ($mapping->sync_status === 'SYNCED') {
                    $pushed++;
                } else {
                    $errors[] = ['enrollmentId' => $enrollmentId, 'message' => (string) ($mapping->sync_error ?? 'Moodle did not accept the enrolment.')];
                }
            } catch (Throwable $e) {
                $errors[] = ['enrollmentId' => $enrollmentId, 'message' => $e->getMessage()];
            }
        }

        Log::info('Bulk enrollment push complete', ['pushed' => $pushed, 'errors' => count($errors)]);

        return ['pushed' => $pushed, 'failed' => count($errors), 'errors' => $errors];
    }

    /**
     * The lecturer-side twin of pushEnrollment() — direct request,
     * 2026-09-23: "the tutor should also be created on moodle and they
     * can be able to move to moodle and see the courses they have
     * created... the role they would have on moodle is the role of a
     * teacher." pushUser() already resolves a lecturer to Moodle's
     * 'editingteacher' role (the user-facing "Teacher" role — able to
     * edit course content; the 'teacher' shortname is "Non-editing
     * teacher" and can't) and creates their bare account, but until now
     * nothing ever enrolled them into their assigned course's actual
     * Moodle course as that role — only students (pushEnrollment(),
     * hardcoded roleid=5) and the sync bot (ensureSyncBotEnrolled()) were
     * ever enrolled anywhere. roleid 3 = editingteacher, same Moodle
     * standard id this file's sync bot already defaults to
     * (config('moodle.sync_bot_role_id')).
     *
     * Auto-pushes the course if it isn't synced yet (same as
     * pushEnrollment()); unlike that method, does NOT abort if the
     * lecturer's own Moodle account isn't synced yet — auto-pushes it
     * first instead, since a lecturer being assigned to their first
     * offering is a completely plausible order of events (assigned
     * before CreateLecturerRequest's own auto-push had a chance to run,
     * or before this feature existed at all for an already-created
     * lecturer).
     */
    public function pushLecturerAssignment(int $offeringLecturerId, User $admin): MoodleSyncLecturerAssignment
    {
        /** @var CourseOfferingLecturer $offeringLecturer */
        $offeringLecturer = CourseOfferingLecturer::query()->with('lecturer.user')->findOrFail($offeringLecturerId);

        $syncUser = MoodleSyncUser::query()->where('user_id', $offeringLecturer->lecturer->user_id)->first();
        $syncUser ??= $this->pushUser($offeringLecturer->lecturer->user_id, $admin);

        $syncCourse = MoodleSyncCourse::query()->where('course_offering_id', $offeringLecturer->offering_id)->first();
        $syncCourse ??= $this->pushCourse($offeringLecturer->offering_id, $admin);

        $mapping = MoodleSyncLecturerAssignment::query()->firstOrNew(['offering_lecturer_id' => $offeringLecturerId]);
        $old = $mapping->exists ? $mapping->only(['sync_status', 'sync_error']) : null;
        $mapping->fill([
            'moodle_sync_user_id' => $syncUser->id,
            'moodle_sync_course_id' => $syncCourse->id,
            'sync_direction' => 'PUSH',
        ]);

        try {
            abort_if($syncUser->sync_status !== 'SYNCED', Response::HTTP_BAD_GATEWAY, 'Lecturer is not synced to Moodle.');
            abort_if($syncCourse->sync_status !== 'SYNCED', Response::HTTP_BAD_GATEWAY, 'Course is not synced to Moodle.');

            // Real request, 2026-09-23 (sandbox/tutor-moodle-sync/
            // API_CONTRACTS.md §2): role-mapped, not hardcoded —
            // 'primary' is the course's actual instructor (Moodle
            // roleid 3, editingteacher/"Teacher"); 'assistant'/
            // 'tutorial' get roleid 4 (teacher/"Non-editing teacher") —
            // able to grade, not restructure a course they don't own.
            $roles = app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class);
            $moodleRoleId = $offeringLecturer->role === 'primary' ? $roles->editingTeacher() : $roles->teacher();

            $this->api->enrolUsers([[
                'roleid' => $moodleRoleId,
                'userid' => $syncUser->moodle_user_id,
                'courseid' => $syncCourse->moodle_course_id,
            ]]);

            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncLecturerAssignment', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['offeringLecturerId' => $offeringLecturerId, 'status' => $mapping->sync_status, 'syncError' => $mapping->sync_error]]);
        Log::info('Lecturer assignment push attempted', ['offeringLecturerId' => $offeringLecturerId, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * Direct request, 2026-09-23 (sandbox/tutor-moodle-sync/
     * API_CONTRACTS.md §2, "Auto-unenrol on removal") — the reverse of
     * pushLecturerAssignment(). Called with raw Moodle ids rather than an
     * offeringLecturerId, since by the time this runs the
     * CourseOfferingLecturer row (and its cascade-deleted
     * MoodleSyncLecturerAssignment mapping) is already gone — the
     * caller (CourseOfferingController::removeLecturer()) captures both
     * ids before deleting. Uses unenrolUsers(), which — same documented
     * caveat as everywhere else this codebase calls it — requires
     * enrol_manual_unenrol_users enabled on the configured webservice
     * token; not enabled by default.
     */
    public function unenrolLecturerFromCourse(int $moodleUserId, int $moodleCourseId, User $admin): void
    {
        $this->api->unenrolUsers([[
            'userid' => $moodleUserId,
            'courseid' => $moodleCourseId,
        ]]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncLecturerAssignment', 'entityId' => 0, 'newValues' => ['direction' => 'UNENROL', 'moodleUserId' => $moodleUserId, 'moodleCourseId' => $moodleCourseId]]);
        Log::info('Lecturer unenrolled from Moodle course', ['moodleUserId' => $moodleUserId, 'moodleCourseId' => $moodleCourseId]);
    }

    // ─── Cohort Sync (Multi-Program Platform §C) ─────────────

    /**
     * Pushes one Program+AcademicSession(+Level) cohort to Moodle — same
     * idnumber-keyed mapping pattern as pushCategory() above. Idempotent:
     * firstOrNew on the composite key updates the existing mapping (e.g. a
     * name change) rather than duplicating, same as pushCategory().
     */
    public function pushCohort(int $programId, int $academicSessionId, ?int $levelId, User $admin): MoodleSyncCohort
    {
        $program = Program::query()->findOrFail($programId);
        $session = AcademicSession::query()->findOrFail($academicSessionId);
        $level = $levelId !== null ? Level::query()->find($levelId) : null;

        $name = trim("{$program->name} — {$session->name}" . ($level !== null ? " ({$level->name})" : ''));
        $idnumber = "program:{$programId}:session:{$academicSessionId}" . ($levelId !== null ? ":level:{$levelId}" : '');

        $mapping = MoodleSyncCohort::query()->firstOrNew([
            'program_id' => $programId,
            'academic_session_id' => $academicSessionId,
            'level_id' => $levelId,
        ]);
        $old = $mapping->exists ? $mapping->only(['sync_status', 'moodle_cohort_id', 'sync_error']) : null;
        $mapping->fill(['name' => $name]);

        try {
            $result = $this->api->createCohorts([['name' => $name, 'idnumber' => $idnumber, 'visible' => 1]]);
            $moodleCohortId = $result[0]['id'] ?? null;
            abort_if($moodleCohortId === null, Response::HTTP_BAD_GATEWAY, 'Moodle did not return a cohort id.');

            $mapping->moodle_cohort_id = $moodleCohortId;
            $mapping->sync_status = 'SYNCED';
            $mapping->sync_error = null;
            $mapping->last_sync_at = now();
        } catch (Throwable $e) {
            $mapping->sync_status = 'FAILED';
            $mapping->sync_error = $e->getMessage();
        }

        $mapping->save();

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCohort', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['programId' => $programId, 'academicSessionId' => $academicSessionId, 'levelId' => $levelId, 'status' => $mapping->sync_status, 'moodleCohortId' => $mapping->moodle_cohort_id, 'syncError' => $mapping->sync_error]]);
        Log::info('Cohort push attempted', ['programId' => $programId, 'academicSessionId' => $academicSessionId, 'levelId' => $levelId, 'status' => $mapping->sync_status]);

        return $mapping;
    }

    /**
     * memberCount is computed locally (StudentEnrollment rows currently
     * ENROLLED matching this cohort's scope) rather than a live Moodle
     * round-trip per row — a per-row API call on every list load doesn't
     * scale, and the contract itself calls this "implementer's call".
     *
     * @return \Illuminate\Support\Collection<int, array{cohort: MoodleSyncCohort, memberCount: int}>
     */
    public function listCohortsWithMemberCount(): \Illuminate\Support\Collection
    {
        return MoodleSyncCohort::query()
            ->with(['program', 'academicSession', 'level'])
            ->get()
            ->map(fn(MoodleSyncCohort $cohort) => ['cohort' => $cohort, 'memberCount' => $this->cohortEnrollmentCount($cohort)]);
    }

    /**
     * Called from EnrollmentService::enroll()/drop() right alongside the
     * existing pushEnrollment() call, same never-roll-back-the-enrollment-
     * on-Moodle-failure discipline (the caller wraps this in its own
     * try/catch). No-ops (quietly, not an error) when the cohort hasn't
     * been pushed to Moodle yet or the student hasn't been Moodle-synced
     * yet — same deferral pushEnrollment() already accepts for an unsynced
     * student; membership gets picked up by a later syncCohortMembers()
     * reconciliation run instead.
     */
    public function syncCohortMembership(StudentEnrollment $enrollment, bool $add): void
    {
        $enrollment->loadMissing('student');
        $student = $enrollment->student;
        if ($student === null) {
            return;
        }

        $semester = Semester::query()->find($enrollment->semester_id);
        if ($semester === null) {
            return;
        }

        $cohort = MoodleSyncCohort::query()->firstOrCreate([
            'program_id' => $student->program_id,
            'academic_session_id' => $semester->academic_session_id,
            'level_id' => $student->current_level_id,
        ], [
            'name' => "Program {$student->program_id} — Session {$semester->academic_session_id}",
            'sync_status' => 'PENDING',
        ]);

        if ($cohort->moodle_cohort_id === null) {
            return;
        }

        $syncUser = MoodleSyncUser::query()->where('user_id', $student->user_id)->first();
        if ($syncUser === null) {
            return;
        }

        $member = ['cohorttype' => ['type' => 'id', 'value' => $cohort->moodle_cohort_id], 'usertype' => ['type' => 'id', 'value' => $syncUser->moodle_user_id]];

        if ($add) {
            $this->api->addCohortMembers([$member]);
            MoodleSyncCohortMember::query()->firstOrCreate(['moodle_sync_cohort_id' => $cohort->id, 'moodle_sync_user_id' => $syncUser->id]);
        } else {
            $this->api->deleteCohortMembers([$member]);
            MoodleSyncCohortMember::query()->where(['moodle_sync_cohort_id' => $cohort->id, 'moodle_sync_user_id' => $syncUser->id])->delete();
        }
    }

    /**
     * Manual reconciliation — recomputes the "should be" member set from
     * real ENROLLED enrollments and diffs it against
     * moodle_sync_cohort_members (the local record of what we last told
     * Moodle — see that table's migration docblock for why it exists;
     * Moodle's core cohort web services have no "get current members" call
     * to diff against directly).
     *
     * @return array{added: int, removed: int, unchanged: int}
     */
    public function syncCohortMembers(MoodleSyncCohort $cohort): array
    {
        abort_if($cohort->moodle_cohort_id === null, Response::HTTP_BAD_REQUEST, 'This cohort has not been pushed to Moodle yet.');

        $semesterIds = Semester::query()->where('academic_session_id', $cohort->academic_session_id)->pluck('id');

        $shouldBeUserIds = StudentEnrollment::query()
            ->where('status', 'ENROLLED')
            ->whereIn('semester_id', $semesterIds)
            ->whereHas('student', fn($q) => $q->where('program_id', $cohort->program_id)->when($cohort->level_id !== null, fn($q2) => $q2->where('current_level_id', $cohort->level_id)))
            ->with('student')
            ->get()
            ->map(fn(StudentEnrollment $e) => MoodleSyncUser::query()->where('user_id', $e->student->user_id)->value('id'))
            ->filter()
            ->unique()
            ->values();

        $trackedUserIds = MoodleSyncCohortMember::query()->where('moodle_sync_cohort_id', $cohort->id)->pluck('moodle_sync_user_id');

        $toAdd = $shouldBeUserIds->diff($trackedUserIds);
        $toRemove = $trackedUserIds->diff($shouldBeUserIds);
        $unchanged = $shouldBeUserIds->intersect($trackedUserIds)->count();

        $syncUsers = MoodleSyncUser::query()->whereIn('id', $toAdd->merge($toRemove))->get()->keyBy('id');

        foreach ($toAdd as $syncUserId) {
            $syncUser = $syncUsers->get($syncUserId);
            if ($syncUser === null) {
                continue;
            }
            $this->api->addCohortMembers([['cohorttype' => ['type' => 'id', 'value' => $cohort->moodle_cohort_id], 'usertype' => ['type' => 'id', 'value' => $syncUser->moodle_user_id]]]);
            MoodleSyncCohortMember::query()->firstOrCreate(['moodle_sync_cohort_id' => $cohort->id, 'moodle_sync_user_id' => $syncUserId]);
        }

        foreach ($toRemove as $syncUserId) {
            $syncUser = $syncUsers->get($syncUserId);
            if ($syncUser === null) {
                continue;
            }
            $this->api->deleteCohortMembers([['cohorttype' => ['type' => 'id', 'value' => $cohort->moodle_cohort_id], 'usertype' => ['type' => 'id', 'value' => $syncUser->moodle_user_id]]]);
            MoodleSyncCohortMember::query()->where(['moodle_sync_cohort_id' => $cohort->id, 'moodle_sync_user_id' => $syncUserId])->delete();
        }

        return ['added' => $toAdd->count(), 'removed' => $toRemove->count(), 'unchanged' => $unchanged];
    }

    private function cohortEnrollmentCount(MoodleSyncCohort $cohort): int
    {
        $semesterIds = Semester::query()->where('academic_session_id', $cohort->academic_session_id)->pluck('id');

        return StudentEnrollment::query()
            ->where('status', 'ENROLLED')
            ->whereIn('semester_id', $semesterIds)
            ->whereHas('student', fn($q) => $q->where('program_id', $cohort->program_id)->when($cohort->level_id !== null, fn($q2) => $q2->where('current_level_id', $cohort->level_id)))
            ->count();
    }

    public function pullEnrollments(int $moodleCourseId, User $admin): array
    {
        // Not implemented: MoodleApiClient has no enrolment-fetch capability at all — it
        // only wraps enrolUsers() (a write call to enrol_manual_enrol_users). There is no
        // wrapper for core_enrol_get_enrolled_users or any other Moodle web-service
        // function that reads course enrolments, so this stays a documented no-op until
        // that capability is added to MoodleApiClient, rather than a fabricated call.
        Log::warning('Enrollment pull not implemented — MoodleApiClient has no enrolment-fetch capability', ['moodleCourseId' => $moodleCourseId]);
        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncEnrollment', 'entityId' => 0, 'newValues' => ['direction' => 'PULL', 'moodleCourseId' => $moodleCourseId, 'note' => 'not implemented - MoodleApiClient has no enrolment-fetch capability']]);

        return ['pulled' => 0, 'implemented' => false, 'error' => 'MoodleApiClient has no enrolment-fetch capability.'];
    }

    // ─── Student Tuition-Verified Trigger ───────────────────────

    /**
     * workflow §5 — the critical trigger. Called by PaymentService once a
     * tuition invoice is verified: creates the Moodle account, then enrolls
     * the student in every course they're currently ENROLLED in.
     */
    public function onTuitionVerified(int $userId): void
    {
        /** @var User $user */
        $user = User::query()->with('student')->findOrFail($userId);
        abort_if($user->student === null, Response::HTTP_BAD_REQUEST, 'User has no student record yet.');

        $admin = $user; // System-triggered; attributed to the student's own user id for audit purposes.
        $syncUser = $this->pushUser($userId, $admin);

        if ($syncUser->sync_status !== 'SYNCED') {
            Log::warning('Moodle user sync failed on tuition verification, enrollments skipped', ['userId' => $userId, 'error' => $syncUser->sync_error]);

            return;
        }

        $enrollmentIds = StudentEnrollment::query()->where('student_id', $user->student->id)->where('status', 'ENROLLED')->pluck('id');

        foreach ($enrollmentIds as $enrollmentId) {
            try {
                $this->pushEnrollment($enrollmentId, $admin);
            } catch (Throwable $e) {
                Log::warning('Moodle enrollment push failed during tuition-verified sync', ['enrollmentId' => $enrollmentId, 'error' => $e->getMessage()]);
            }
        }

        Log::info('Tuition-verified Moodle sync complete', ['userId' => $userId, 'enrollmentsAttempted' => $enrollmentIds->count()]);
    }

    // ─── Assessment Sync (pull-only) ────────────────────────────

    public function pullAssessments(?int $moodleCourseId, User $admin): array
    {
        $courses = $moodleCourseId !== null
            ? MoodleSyncCourse::query()->where('moodle_course_id', $moodleCourseId)->get()
            : MoodleSyncCourse::query()->where('sync_status', 'SYNCED')->get();

        $upserted = 0;
        $errors = [];

        foreach ($courses as $course) {
            try {
                $assignments = $this->api->getAssignments([$course->moodle_course_id]);

                foreach (($assignments['courses'][0]['assignments'] ?? []) as $assignment) {
                    // isVisible is deliberately excluded from the shared update payload — an
                    // admin may have hidden this assessment locally, and re-syncing must not
                    // clobber that. It's only defaulted true for a brand-new row (see below).
                    $values = [
                        'moodle_sync_course_id' => $course->id,
                        'assessment_type' => 'assignment',
                        'name' => $assignment['name'],
                        'description' => $assignment['intro'] ?? null,
                        'due_date' => ! empty($assignment['duedate']) ? now()->setTimestamp($assignment['duedate']) : null,
                        'max_grade' => $assignment['grade'] ?? null,
                        'last_sync_at' => now(),
                    ];

                    // Matched on (moodle_assessment_id, assessment_type), not
                    // moodle_assessment_id alone - mod_assign and mod_quiz each
                    // have their own independent id sequence in Moodle, so an
                    // assignment and a quiz can legitimately share a numeric id.
                    $matchKey = ['moodle_assessment_id' => $assignment['id'], 'assessment_type' => 'assignment'];
                    $existing = MoodleSyncAssessment::query()->where($matchKey)->first();

                    if ($existing === null) {
                        $values['is_visible'] = true;
                    }

                    MoodleSyncAssessment::query()->updateOrCreate($matchKey, $values);
                    $upserted++;
                }
            } catch (Throwable $e) {
                $errors[] = ['moodleCourseId' => $course->moodle_course_id, 'message' => 'assignments: ' . $e->getMessage()];
            }

            // Real gap found 2026-09-10: this method only ever pulled
            // assignments - MoodleApiClient::getQuizzesByCourses() already
            // existed and is enabled for this app's webservice service,
            // but nothing called it, so a real quiz visible on Moodle
            // (e.g. "SOC 102 - Quiz") never reached the portal at all. In
            // its own try/catch so a quiz-fetch failure never blocks
            // assignments for the same course, or vice versa.
            try {
                $quizzes = $this->api->getQuizzesByCourses([$course->moodle_course_id]);

                foreach (($quizzes['quizzes'] ?? []) as $quiz) {
                    $values = [
                        'moodle_sync_course_id' => $course->id,
                        'assessment_type' => 'quiz',
                        'name' => $quiz['name'],
                        'description' => $quiz['intro'] ?? null,
                        'due_date' => ! empty($quiz['timeclose']) ? now()->setTimestamp($quiz['timeclose']) : null,
                        'max_grade' => $quiz['grade'] ?? null,
                        'last_sync_at' => now(),
                    ];

                    $matchKey = ['moodle_assessment_id' => $quiz['id'], 'assessment_type' => 'quiz'];
                    $existing = MoodleSyncAssessment::query()->where($matchKey)->first();

                    if ($existing === null) {
                        $values['is_visible'] = true;
                    }

                    MoodleSyncAssessment::query()->updateOrCreate($matchKey, $values);
                    $upserted++;
                }
            } catch (Throwable $e) {
                $errors[] = ['moodleCourseId' => $course->moodle_course_id, 'message' => 'quizzes: ' . $e->getMessage()];
            }
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncAssessment', 'entityId' => 0, 'newValues' => ['upserted' => $upserted, 'errors' => count($errors)]]);
        Log::info('Assessments pulled', ['upserted' => $upserted, 'errors' => count($errors)]);

        return ['upserted' => $upserted, 'errors' => $errors];
    }

    public function pullAllAssessments(User $admin): array
    {
        return $this->pullAssessments(null, $admin);
    }

    /**
     * workflow §8 "Student View" — nearest-deadline-first, only courses the
     * student is Moodle-synced-enrolled in.
     */
    public function getUpcomingAssessments(User $user): array
    {
        $syncUser = MoodleSyncUser::query()->where('user_id', $user->id)->first();

        if ($syncUser === null) {
            return [];
        }

        $courseIds = MoodleSyncEnrollment::query()->where('moodle_sync_user_id', $syncUser->id)->pluck('moodle_sync_course_id');

        return MoodleSyncAssessment::query()
            ->with('course.courseOffering.course')
            ->whereIn('moodle_sync_course_id', $courseIds)
            ->where('is_visible', true)
            ->where(fn($q) => $q->whereNull('due_date')->orWhere('due_date', '>', now()))
            ->orderBy('due_date')
            ->get()
            ->all();
    }

    // ─── Grade Sync (pull-only, read-only) ──────────────────────

    /**
     * Reads straight from Moodle's own `grade_items`/`grade_grades` tables
     * (via MoodleDbReader) instead of the gradereport_user_get_grades_table
     * web-service call — one query per course instead of one per enrolled
     * user, and `finalgrade`/`grademax` come from real columns rather than
     * parsing a rendered HTML-ish table response. Only rows for a Moodle
     * user already mapped to a portal account (MoodleSyncUser) are stored;
     * everything else in Moodle is out of scope for the portal's sync.
     */
    public function pullGrades(?int $moodleCourseId, User $admin): array
    {
        $courses = $moodleCourseId !== null
            ? MoodleSyncCourse::query()->where('moodle_course_id', $moodleCourseId)->get()
            : MoodleSyncCourse::query()->where('sync_status', 'SYNCED')->get();

        $upserted = 0;
        $errors = [];

        foreach ($courses as $course) {
            try {
                $items = $this->moodleDb->table('grade_items')->where('courseid', $course->moodle_course_id)->get();
                if ($items->isEmpty()) {
                    continue;
                }

                $gradesByItemId = $this->moodleDb->table('grade_grades')
                    ->whereIn('itemid', $items->pluck('id'))
                    ->whereNotNull('finalgrade')
                    ->get()
                    ->groupBy('itemid');

                $moodleUserIds = $gradesByItemId->flatten(1)->pluck('userid')->unique()->values();
                if ($moodleUserIds->isEmpty()) {
                    continue;
                }

                $syncUsersByMoodleId = MoodleSyncUser::query()
                    ->whereIn('moodle_user_id', $moodleUserIds)
                    ->get()
                    ->keyBy('moodle_user_id');

                foreach ($items as $item) {
                    foreach (($gradesByItemId->get($item->id) ?? []) as $grade) {
                        $syncUser = $syncUsersByMoodleId->get($grade->userid);
                        if ($syncUser === null) {
                            continue;
                        }

                        MoodleSyncGrade::query()->updateOrCreate(
                            [
                                'moodle_sync_course_id' => $course->id,
                                'moodle_sync_user_id' => $syncUser->id,
                                'moodle_grade_item_id' => $item->id,
                            ],
                            [
                                // B16 item 1 (found live 2026-09-26) — Moodle's
                                // own course-total row (itemtype 'course') has
                                // a real, permanent null itemname by design
                                // (it's not a regular activity item), so it
                                // fell through to the generic "Item {id}"
                                // placeholder — indistinguishable from an
                                // actual assignment/quiz with a missing name,
                                // and easy to mistake for one of those in the
                                // UI (the exact confusion this was found
                                // from). A genuinely nameless activity item
                                // (itemtype 'mod' with no itemname) still
                                // falls through to the same placeholder,
                                // which is correct — only 'course' gets the
                                // special label.
                                'item_name' => $item->itemname ?? ($item->itemtype === 'course' ? 'Course total' : "Item {$item->id}"),
                                'grade' => $grade->finalgrade,
                                'max_grade' => $item->grademax,
                                'feedback' => $grade->feedback,
                                'graded_at' => $grade->timemodified ? Carbon::createFromTimestamp($grade->timemodified) : null,
                                'last_sync_at' => now(),
                            ]
                        );
                        $upserted++;
                    }
                }
            } catch (Throwable $e) {
                $errors[] = ['moodleCourseId' => $course->moodle_course_id, 'message' => $e->getMessage()];
            }
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncGrade', 'entityId' => 0, 'newValues' => ['upserted' => $upserted, 'errors' => count($errors)]]);
        Log::info('Grades pulled', ['upserted' => $upserted, 'errors' => count($errors)]);

        return ['upserted' => $upserted, 'errors' => $errors];
    }

    public function pullAllGrades(User $admin): array
    {
        return $this->pullGrades(null, $admin);
    }

    /**
     * MISSING_BACKEND_APIS.md §2.15 GET /moodle-sync/courses/my — resolves
     * the caller's own enrolled course offerings joined with each
     * offering's Moodle sync mapping. Students are auto-enrolled once
     * tuition is paid (per that doc's own note), so "which courses" is
     * already real via StudentEnrollment; this only adds the moodleCourseId/
     * syncStatus join that lets the frontend gate the SSO launch button.
     */
    public function getMyCourses(User $user): array
    {
        $student = \App\Models\User\Student::query()->where('user_id', $user->id)->first();
        if ($student === null) {
            return [];
        }

        return StudentEnrollment::query()
            ->with(['offering.course', 'offering.semester', 'offering.moodleSyncCourse', 'offering.lecturers.lecturer.user'])
            ->where('student_id', $student->id)
            ->where('status', 'ENROLLED')
            ->get()
            ->map(function (StudentEnrollment $e) {
                $offering = $e->offering;
                $primaryLecturer = $offering->lecturers->first()?->lecturer;

                return [
                    'courseOfferingId' => $offering->id,
                    'courseCode' => $offering->course->code,
                    'courseTitle' => $offering->course->title,
                    'creditUnits' => $offering->course->credit_units,
                    'lecturerName' => $primaryLecturer === null ? null : trim(($primaryLecturer->user->first_name ?? '') . ' ' . ($primaryLecturer->user->last_name ?? '')),
                    'semesterName' => $offering->semester->name,
                    'moodleCourseId' => $offering->moodleSyncCourse?->moodle_course_id,
                    'syncStatus' => $offering->moodleSyncCourse?->sync_status ?? 'PENDING',
                ];
            })
            ->values()
            ->all();
    }

    public function getMyGrades(User $user): array
    {
        $syncUser = MoodleSyncUser::query()->where('user_id', $user->id)->first();

        if ($syncUser === null) {
            return [];
        }

        return MoodleSyncGrade::query()
            ->with('course.courseOffering.course')
            ->where('moodle_sync_user_id', $syncUser->id)
            ->get()
            ->all();
    }

    // ─── Calendar & Zoom Sync (pull-only) ───────────────────────

    public function pullCalendarEvents(?int $moodleCourseId, User $admin): array
    {
        $courses = $moodleCourseId !== null
            ? MoodleSyncCourse::query()->where('moodle_course_id', $moodleCourseId)->get()
            : MoodleSyncCourse::query()->where('sync_status', 'SYNCED')->get();

        $upserted = 0;
        $errors = [];

        foreach ($courses as $course) {
            try {
                $result = $this->api->getCalendarEvents(['events' => ['courseids' => [$course->moodle_course_id]]]);

                foreach (($result['events'] ?? []) as $event) {
                    $isZoom = Str::contains(Str::lower($event['modulename'] ?? ''), 'zoom');

                    MoodleSyncCalendarEvent::query()->updateOrCreate(
                        ['moodle_event_id' => $event['id']],
                        [
                            'moodle_sync_course_id' => $course->id,
                            'event_type' => $isZoom ? 'zoom' : $this->normalizeCalendarEventType($event['eventtype'] ?? null),
                            'name' => $event['name'],
                            'description' => $event['description'] ?? null,
                            'start_date' => now()->setTimestamp($event['timestart']),
                            'end_date' => ! empty($event['timeduration']) ? now()->setTimestamp($event['timestart'] + $event['timeduration']) : null,
                            'meeting_url' => $isZoom ? ($event['url'] ?? null) : null,
                            'is_visible' => true,
                            'last_sync_at' => now(),
                        ]
                    );
                    $upserted++;
                }
            } catch (Throwable $e) {
                $errors[] = ['moodleCourseId' => $course->moodle_course_id, 'message' => $e->getMessage()];
            }
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'SYNC', 'entityType' => 'MoodleSyncCalendarEvent', 'entityId' => 0, 'newValues' => ['upserted' => $upserted, 'errors' => count($errors)]]);
        Log::info('Calendar events pulled', ['upserted' => $upserted, 'errors' => count($errors)]);

        return ['upserted' => $upserted, 'errors' => $errors];
    }

    /**
     * moodle_sync_UI_README.md gap report §4 — the admin Calendar & Zoom
     * page crashed on a real synced event ("Element type is invalid...
     * Icon") because Moodle's own `eventtype` field is far richer than the
     * 4-value set (zoom|course|site|user) this API's contract was built
     * around — this app's own `zoom` value doesn't even exist on Moodle's
     * side (it's inferred separately above from `modulename`). Real
     * Moodle eventtype values include, at minimum, per-activity ones like
     * `due`/`gradingdue`/`open`/`close`/`expectcompletionon` (assignments,
     * quizzes, and similar), plus `category` and `group` — all of these
     * are course-scoped in exactly the sense this app's own `course`
     * bucket already means, so they normalize there rather than getting
     * a 5th+ value the frontend would also have to special-case. `site`
     * and `user` pass through unchanged since those already match.
     */
    private function normalizeCalendarEventType(?string $moodleEventType): string
    {
        return match ($moodleEventType) {
            'site' => 'site',
            'user' => 'user',
            default => 'course',
        };
    }

    public function getUpcomingEvents(User $user): array
    {
        $syncUser = MoodleSyncUser::query()->where('user_id', $user->id)->first();
        $courseIds = $syncUser !== null
            ? MoodleSyncEnrollment::query()->where('moodle_sync_user_id', $syncUser->id)->pluck('moodle_sync_course_id')
            : collect();

        return MoodleSyncCalendarEvent::query()
            ->with('course.courseOffering.course')
            ->where(fn($q) => $q->whereIn('moodle_sync_course_id', $courseIds)->orWhereNull('moodle_sync_course_id'))
            ->where('is_visible', true)
            ->where('start_date', '>', now())
            ->orderBy('start_date')
            ->get()
            ->all();
    }
}
