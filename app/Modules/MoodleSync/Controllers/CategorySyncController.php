<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\PushCategoryRequest;
use App\Modules\MoodleSync\Requests\ResolveCategoryRequest;
use App\Modules\MoodleSync\Services\CategoryMajorProgramResolver;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Structure Portal restructure, api-v2.md §"Moodle Category Sync" —
 * generic-tree-backed, replaces the old (entity_type, entity_id) version.
 */
class CategorySyncController extends Controller
{
    use AuthorizesMoodleSync;
    use ScopesByMajorProgram;

    public function __construct(
        private readonly MoodleSyncService $sync,
        private readonly CategoryMajorProgramResolver $majorPrograms,
        private readonly MoodleApiClient $api,
        private readonly MoodleDbReader $moodleDb,
    )
    {
    }

    /**
     * A36: keeps only categories inside the caller's major-program scope (and ?majorProgramId=).
     * A category with no resolvable major program is visible to unrestricted callers only.
     *
     * @param \Illuminate\Support\Collection<int, MoodleSyncCategory> $rows
     * @return \Illuminate\Support\Collection<int, MoodleSyncCategory>
     */
    private function inScope(\Illuminate\Support\Collection $rows, \App\Models\User $user, Request $request)
    {
        $ids = $this->resolveMajorProgramScopeIds($user, $request);

        return $ids === null ? $rows : $rows->filter(fn (MoodleSyncCategory $c) => in_array($this->majorPrograms->forCategory($c), $ids, true))->values();
    }

    /**
     * Hidden-category display rule (2026-10-08). "Pull All from Moodle"
     * stores every Moodle category, hidden ones included (see
     * MoodleSyncService::pullCategories()), but the Categories screen should
     * only show what's visible in Moodle. So every list endpoint here hides
     * rows with moodle_visible = false by default. Pass ?includeHidden=1 to
     * get them back (e.g. for an admin "show hidden" toggle); each row's
     * `moodleVisible` field says which is which.
     */
    private function applyVisibilityFilter(\Illuminate\Database\Eloquent\Builder $query, Request $request): void
    {
        if (! $request->boolean('includeHidden')) {
            $query->where('moodle_visible', true);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);

        $query = MoodleSyncCategory::query()->with('academicUnit')->orderByDesc('id');
        $this->applyVisibilityFilter($query, $request);
        if ($request->filled('status')) {
            $query->where('sync_status', $request->query('status'));
        }

        return response()->json(['data' => $this->inScope($query->get(), $user, $request)->map(fn(MoodleSyncCategory $c) => $this->serialize($c))->values()->all()]);
    }

    /** GET /needs-mapping — literal route, registered before the {category} wildcard. */
    public function needsMapping(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);

        $query = MoodleSyncCategory::query()->with('academicUnit')->where('needs_mapping', true)->orderByDesc('id');
        $this->applyVisibilityFilter($query, $request);
        $rows = $this->inScope($query->get(), $user, $request);

        return response()->json(['data' => $rows->map(fn(MoodleSyncCategory $c) => $this->serialize($c))->values()->all()]);
    }

    /**
     * GET /health — literal route, registered before the {category} wildcard.
     * Added 2026-10-07: the admin Categories page calls this on load and was
     * getting 404s. Reports whether both Moodle links a sync needs are up
     * (the web-service API for push, the read-only DB for pull) plus the
     * state of the caller's in-scope category mappings. Never throws on a
     * Moodle failure — that's what it exists to report.
     */
    public function health(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);

        try {
            $site = $this->api->getSiteInfo();
            $moodleApi = ['reachable' => true, 'siteName' => $site['sitename'] ?? null, 'error' => null];
        } catch (\Throwable $e) {
            $moodleApi = ['reachable' => false, 'siteName' => null, 'error' => $e->getMessage()];
        }

        $moodleDb = $this->moodleDb->testConnection();

        $rows = $this->inScope(MoodleSyncCategory::query()->get(), $user, $request);
        // Counts describe the VISIBLE categories — the ones the Categories
        // screen lists (see applyVisibilityFilter()) — so a hidden category
        // the admin can't see never turns the status "degraded".
        // hiddenInMoodle reports the stored-but-not-listed remainder.
        $visible = $rows->where('moodle_visible', true);
        $categories = [
            'total' => $visible->count(),
            'synced' => $visible->where('sync_status', 'SYNCED')->count(),
            'pending' => $visible->where('sync_status', 'PENDING')->count(),
            'failed' => $visible->where('sync_status', 'FAILED')->count(),
            'needsMapping' => $visible->where('needs_mapping', true)->count(),
            'hiddenInMoodle' => $rows->count() - $visible->count(),
            'lastSyncAt' => optional($rows->max('last_sync_at'))?->toISOString(),
        ];

        $status = match (true) {
            ! $moodleApi['reachable'] && ! $moodleDb['connected'] => 'down',
            ! $moodleApi['reachable'] || ! $moodleDb['connected'] || $categories['failed'] > 0 || $categories['needsMapping'] > 0 => 'degraded',
            default => 'ok',
        };

        return response()->json(['data' => [
            'status' => $status,
            'checkedAt' => now()->toISOString(),
            'moodleApi' => $moodleApi,
            'moodleDb' => $moodleDb,
            'categories' => $categories,
        ]]);
    }

    public function show(Request $request, MoodleSyncCategory $category): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $category->loadMissing('academicUnit');
        $this->assertMajorProgramInScope($user, $this->majorPrograms->forCategory($category));

        return response()->json(['data' => $this->serialize($category)]);
    }

    public function push(PushCategoryRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->pushCategory($request->validated('academicUnitId'), $admin);

        return response()->json(['data' => $this->serialize($mapping)], Response::HTTP_CREATED);
    }

    public function pushSubtree(Request $request, int $rootUnitId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mappings = $this->sync->pushCategorySubtree($rootUnitId, $admin);

        return response()->json(['data' => collect($mappings)->map(fn(MoodleSyncCategory $c) => $this->serialize($c))->values()->all()], Response::HTTP_CREATED);
    }

    public function pull(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCategories($admin)], Response::HTTP_CREATED);
    }

    public function pullOne(Request $request, int $moodleCategoryId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->pullCategory($moodleCategoryId, $admin)], Response::HTTP_CREATED);
    }

    public function resolve(ResolveCategoryRequest $request, MoodleSyncCategory $category): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $mapping = $this->sync->resolveCategory($category->id, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($mapping)]);
    }

    public function destroy(Request $request, MoodleSyncCategory $category): JsonResponse
    {
        $this->requireAdmin($request);
        $category->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * POST /moodle-sync/categories/repair-hierarchy — Admin. New
     * 2026-09-24, direct request (found live — every synced
     * AcademicUnit was landing at root regardless of its real Moodle
     * parent). One-off, idempotent backfill for data resolved before
     * resolveCategory()'s own parent-linking fix (same date) existed —
     * see MoodleSyncService::repairAcademicUnitHierarchy()'s own
     * docblock. Safe to run repeatedly; only ever touches a row whose
     * parent_id doesn't already match its Moodle-resolved parent.
     *
     * B23 (found live 2026-09-28) — `?dryRun=1` previews every change
     * (including which ones would be refused — a MAJOR_PROGRAM move or a
     * cycle) without applying any of them.
     */
    public function repairHierarchy(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        return response()->json(['data' => $this->sync->repairAcademicUnitHierarchy($admin, $request->boolean('dryRun'))]);
    }

    private function serialize(MoodleSyncCategory $c): array
    {
        $unit = $c->relationLoaded('academicUnit') ? $c->academicUnit : null;

        return [
            'id' => $c->id,
            'academicUnitId' => $c->academic_unit_id,
            'majorProgramId' => $this->majorPrograms->forCategory($c),
            'entityName' => $unit?->name,
            'parentId' => $unit?->parent_id,
            'moodleCategoryId' => $c->moodle_category_id,
            'moodleCategoryName' => $c->moodle_category_name,
            'parentMoodleCategoryId' => $c->parent_moodle_category_id,
            'syncStatus' => $c->sync_status,
            'syncDirection' => $c->sync_direction,
            'needsMapping' => $c->needs_mapping,
            'moodleVisible' => $c->moodle_visible,
            // Category auto-map (2026-10-09) — last preview's suggestion for an unmapped row.
            'suggestion' => $c->suggested_type_code === null ? null : [
                'typeCode' => $c->suggested_type_code,
                'code' => $c->suggested_code,
                'confidence' => $c->suggestion_confidence,
                'reason' => $c->suggestion_reason,
            ],
            'lastSyncAt' => optional($c->last_sync_at)?->toISOString(),
            'syncError' => $c->sync_error,
        ];
    }

    /** GET /moodle-sync/categories/programme-check — portal major programmes and programmes against the LMS tree. */
    public function programmeCheck(Request $request, \App\Modules\MoodleSync\Support\ProgrammeSync $check): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $check->report()]);
    }

    /** POST /moodle-sync/categories/programme-check/fix — preview (apply=false) or apply the chosen fixes. */
    public function programmeCheckFix(Request $request, \App\Modules\MoodleSync\Support\ProgrammeSync $check): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            'fixes' => ['required', 'array', 'min:1', 'max:500'],
            'fixes.*.programmeId' => ['required', 'integer'],
            'fixes.*.action' => ['required', 'in:MOVE_STUDENTS,DELETE,SET_MAJOR,MERGE_INTO'],
        ]);

        return response()->json(['data' => $check->apply($data['fixes'], (bool) $data['apply'], $admin)]);
    }
}
