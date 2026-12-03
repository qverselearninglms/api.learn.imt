<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleSyncReconcilePreview;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\AutoMapApplyRequest;
use App\Modules\MoodleSync\Requests\AutoMapPreviewRequest;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleCategoryAutoMapService;
use App\Modules\MoodleSync\Support\MoodleCategoryTree;
use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Category auto-map (2026-10-09) — see MoodleCategoryAutoMapService for how
 * classification and apply work. Same permission as reconcile
 * (moodle-sync.pull): auto-map is a guided, reviewed pull.
 */
class CategoryAutoMapController extends Controller
{
    use AuthorizesMoodleSync;
    use ScopesByMajorProgram;

    public function __construct(
        private readonly MoodleCategoryAutoMapService $autoMap,
        private readonly MoodleApiClient $moodle,
    ) {
    }

    /**
     * GET /moodle-sync/categories/moodle-tree — every category in Moodle,
     * read live: each top-level one (no parent) followed by everything below
     * it, with ids. Feeds the "Moodle root category" picker on a major
     * program. 503 with Moodle's own error when it cannot be reached, so the
     * form can fall back to typing the id.
     */
    public function moodleTree(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        try {
            $categories = $this->moodle->getCategories();
        } catch (Throwable $e) {
            return response()->json(['message' => 'Could not load categories from Moodle: ' . $e->getMessage()], 503);
        }

        return response()->json(['data' => MoodleCategoryTree::flatten($categories)]);
    }

    /** GET /moodle-sync/categories/auto-map/presets — ready-made structure profiles the admin can start from. */
    public function presets(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        return response()->json(['data' => collect(StructureProfile::PRESETS)->map(fn ($profile, $key) => ['key' => $key, 'structureProfile' => $profile])->values()]);
    }

    /** POST /moodle-sync/categories/auto-map/preview */
    public function preview(AutoMapPreviewRequest $request): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');
        $majorProgramId = (int) $request->validated('majorProgramId');
        $this->assertMajorProgramInScope($admin, $majorProgramId);

        return response()->json(['data' => $this->autoMap->preview($majorProgramId, $admin)]);
    }

    /** POST /moodle-sync/categories/auto-map/apply */
    public function apply(AutoMapApplyRequest $request): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');
        // A preview can only be applied by someone whose scope covers its major program.
        $preview = MoodleSyncReconcilePreview::query()->find($request->validated('previewId'));
        $this->assertMajorProgramInScope($admin, isset($preview?->changes['majorProgramId']) ? (int) $preview->changes['majorProgramId'] : null);

        return response()->json(['data' => $this->autoMap->apply($request->validated('previewId'), $request->validated('overrides', []), $admin)]);
    }
}
