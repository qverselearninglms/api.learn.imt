<?php

namespace App\Modules\LegacyMigration\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\LegacyMigration\Reconcile\OldPortalReconcileService;
use App\Modules\User\Services\StudentHistoryService;
use App\Modules\LegacyMigration\Requests\ReconcileApplyRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Old portal reconcile (2026-11-26): migrated people compared across the old
 * portal, the portal's payments, Moodle and the portal itself, with a fix
 * proposed for each. Admins and super admins.
 */
class OldPortalReconcileController extends Controller
{
    public function __construct(private readonly OldPortalReconcileService $reconcile) {}

    /** GET /system/legacy-migration/reconcile */
    public function index(Request $request): JsonResponse
    {
        $this->admin($request);
        try {
            return response()->json(['data' => $this->reconcile->plan()]);
        } catch (Throwable $e) {
            report($e);
            abort(503, 'The old portal could not be read: '.$e->getMessage());
        }
    }

    /** POST /system/legacy-migration/reconcile/apply { items: [{ userId, levelNumber?, entrySessionId? }] } */
    public function apply(ReconcileApplyRequest $request): JsonResponse
    {
        $actor = $this->admin($request);
        @set_time_limit(300);
        $result = $this->reconcile->apply($request->validated()['items'], $actor);

        return response()->json(['data' => $result + ['state' => $this->reconcile->plan()]]);
    }

    /** POST /system/legacy-migration/reconcile/fill-old-reg-numbers */
    public function fillOldRegNumbers(Request $request): JsonResponse
    {
        $actor = $this->admin($request);

        return response()->json(['data' => ['filled' => $this->reconcile->fillOldRegNumbers(null, $actor)]]);
    }

    /**
     * POST /system/legacy-migration/reconcile/rebuild-history { afterId? } (2026-11-26):
     * rebuild students' history from Moodle, 25 at a time; call again with
     * the returned nextAfterId until it is null.
     */
    public function rebuildHistory(Request $request, StudentHistoryService $history): JsonResponse
    {
        $actor = $this->admin($request);
        @set_time_limit(300);
        $after = max(0, (int) $request->input('afterId', 0));
        $students = Student::query()->where('id', '>', $after)->orderBy('id')->limit(25)->get();
        $totals = ['students' => 0, 'enrollmentsAdded' => 0, 'offeringsCreated' => 0, 'standingsAdded' => 0, 'errors' => []];
        foreach ($students as $student) {
            try {
                $r = $history->rebuild($student, $actor->id);
                foreach (['enrollmentsAdded', 'offeringsCreated', 'standingsAdded'] as $k) {
                    $totals[$k] += $r[$k];
                }
            } catch (Throwable $e) {
                $totals['errors'][] = "{$student->matric_number}: ".$e->getMessage();
            }
            $totals['students']++;
        }
        $last = $students->last()?->id;

        return response()->json(['data' => $totals + [
            'nextAfterId' => $students->count() === 25 ? $last : null,
            'remaining' => $last !== null ? Student::query()->where('id', '>', $last)->count() : 0,
        ]]);
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['super_admin', 'admin']), 403, 'Only an admin can reconcile the old portal.');

        return $user;
    }
}
