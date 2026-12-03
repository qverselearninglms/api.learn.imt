<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\ApplyReconcileRequest;
use App\Modules\MoodleSync\Requests\ResetModuleRequest;
use App\Modules\MoodleSync\Services\MoodleReconcileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moodle Sync Reconcile & Reset — sandbox/moodle-sync-reconciliation/
 * API_CONTRACTS.md. {module} is a route param, not a wildcard string —
 * routes/api/moodle_sync.php constrains it to the real module lists so an
 * unknown module 404s (never reaches this controller at all) rather than
 * matching a catch-all and needing its own validation here.
 */
class ReconcileController extends Controller
{
    use AuthorizesMoodleSync;
    use ScopesByMajorProgram;

    public function __construct(private readonly MoodleReconcileService $reconcile)
    {
    }

    /** POST /moodle-sync/{module}/reconcile/preview — reuses moodle-sync.pull, per API_CONTRACTS.md §3 ("it's a safer pull"). */
    public function preview(Request $request, string $module): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        // A36: ?majorProgramId= (and the caller's own scope) narrows which changes the preview lists — and therefore what apply can touch.
        return response()->json(['data' => $this->reconcile->preview($module, $admin, $this->resolveMajorProgramScopeIds($admin, $request))]);
    }

    /** POST /moodle-sync/{module}/reconcile/apply */
    public function apply(ApplyReconcileRequest $request, string $module): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        return response()->json(['data' => $this->reconcile->apply($request->validated('previewId'), $module, $admin)]);
    }

    /** POST /moodle-sync/{module}/reset — needs the new moodle-sync.reset permission (destructive). */
    public function reset(ResetModuleRequest $request, string $module): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.reset');

        $result = $this->reconcile->reset($module, (bool) $request->validated('repull', false), $admin);

        return response()->json(['data' => $result], $result['repullQueued'] ? Response::HTTP_ACCEPTED : Response::HTTP_OK);
    }
}
