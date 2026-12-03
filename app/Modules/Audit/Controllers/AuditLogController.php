<?php

namespace App\Modules\Audit\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Audit\AuditLog;
use App\Models\User;
use App\Modules\Audit\Requests\ListAuditLogsRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only per audit_README.md — audit logs are never created through REST
 * endpoints (see AuditService::log(), called internally by other modules).
 */
class AuditLogController extends Controller
{
    /**
     * Actions treated as "critical" for the dashboard stats card — destructive,
     * financial, or approval/rejection actions. Not part of audit_README.md;
     * this endpoint is a dashboard-only addition, so the definition lives here.
     */
    private const CRITICAL_ACTIONS = ['DELETE', 'APPROVE', 'REJECT', 'PAYMENT'];

    /**
     * Number of trailing days (including today) covered by dailyActivity.
     */
    private const DAILY_ACTIVITY_WINDOW = 14;

    public function stats(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $totalLogs = AuditLog::query()->count();
        $todayLogs = AuditLog::query()->whereDate('created_at', now()->toDateString())->count();
        $uniqueUsers = AuditLog::query()->distinct()->count('user_id');
        $criticalActions = AuditLog::query()->whereIn('action', self::CRITICAL_ACTIONS)->count();

        $actionCounts = AuditLog::query()
            ->select('action')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('action')
            ->pluck('count', 'action');

        $actionBreakdown = collect(AuditService::actions())
            ->map(function (string $action) use ($actionCounts, $totalLogs) {
                $count = (int) ($actionCounts[$action] ?? 0);

                return [
                    'action' => $action,
                    'count' => $count,
                    'percentage' => $totalLogs > 0 ? (int) round($count / $totalLogs * 100) : 0,
                ];
            })
            ->values()
            ->all();

        $entityBreakdown = AuditLog::query()
            ->select('entity_type')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('entity_type')
            ->orderByDesc('count')
            ->get()
            ->map(fn($row) => ['entityType' => $row->entity_type, 'count' => (int) $row->count])
            ->all();

        $dailyRows = AuditLog::query()
            ->selectRaw('DATE(created_at) as date')
            ->selectRaw('COUNT(*) as count')
            ->selectRaw("SUM(CASE WHEN action = 'LOGIN' THEN 1 ELSE 0 END) as logins")
            ->where('created_at', '>=', now()->subDays(self::DAILY_ACTIVITY_WINDOW - 1)->startOfDay())
            ->groupBy('date')
            ->get()
            ->keyBy(fn($row) => (string) $row->date);

        $dailyActivity = [];
        for ($i = self::DAILY_ACTIVITY_WINDOW - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $row = $dailyRows->get($date);
            $count = $row ? (int) $row->count : 0;
            $logins = $row ? (int) $row->logins : 0;

            $dailyActivity[] = [
                'date' => $date,
                'count' => $count,
                'logins' => $logins,
                'mutations' => $count - $logins,
            ];
        }

        $hourlyRows = AuditLog::query()
            ->selectRaw('HOUR(created_at) as hour')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('hour')
            ->pluck('count', 'hour');

        $hourlyActivity = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hourlyActivity[] = ['hour' => $hour, 'count' => (int) ($hourlyRows[$hour] ?? 0)];
        }

        return response()->json([
            'totalLogs' => $totalLogs,
            'todayLogs' => $todayLogs,
            'uniqueUsers' => $uniqueUsers,
            'criticalActions' => $criticalActions,
            'actionBreakdown' => $actionBreakdown,
            'entityBreakdown' => $entityBreakdown,
            'dailyActivity' => $dailyActivity,
            'hourlyActivity' => $hourlyActivity,
        ]);
    }

    public function index(ListAuditLogsRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $query = AuditLog::query()->with('user');

        if (! empty($payload['userId'])) {
            $query->where('user_id', $payload['userId']);
        }
        if (! empty($payload['action'])) {
            $query->where('action', $payload['action']);
        }
        if (! empty($payload['entityType'])) {
            // A48 (2026-09-25, found live) — a comma-separated list
            // (e.g. "ResultSheet,GradeAdjustmentBatch") previously matched
            // zero rows (exact-equals against the whole string); now
            // treated the same way whether one value or several are given.
            $entityTypes = array_filter(array_map('trim', explode(',', $payload['entityType'])));
            $query->whereIn('entity_type', $entityTypes);
        }
        if (! empty($payload['entityId'])) {
            $query->where('entity_id', $payload['entityId']);
        }
        if (! empty($payload['startDate'])) {
            $query->where('created_at', '>=', $payload['startDate']);
        }
        if (! empty($payload['endDate'])) {
            $query->where('created_at', '<=', $payload['endDate']);
        }

        $paginator = $query->orderByDesc('id')->paginate($payload['limit'] ?? 15);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(AuditLog $log) => $this->serialize($log))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, AuditLog $log): JsonResponse
    {
        $this->requireAdmin($request);
        $log->load('user');

        return response()->json(['data' => $this->serialize($log)]);
    }

    public function byUser(Request $request, int $userId): JsonResponse
    {
        $this->requireAdmin($request);
        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);

        $paginator = AuditLog::query()->with('user')->where('user_id', $userId)->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(AuditLog $log) => $this->serialize($log))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function byEntity(Request $request, string $entityType, int $entityId): JsonResponse
    {
        $this->requireAdmin($request);

        $logs = AuditLog::query()
            ->with('user')
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $logs->map(fn(AuditLog $log) => [
                'id' => $log->id,
                'userId' => $log->user_id,
                'user' => $log->user !== null ? [
                    'firstName' => $log->user->first_name,
                    'lastName' => $log->user->last_name,
                ] : null,
                'action' => $log->action,
                'oldValues' => $log->old_values !== null ? json_decode($log->old_values, true) : null,
                'newValues' => $log->new_values !== null ? json_decode($log->new_values, true) : null,
                'createdAt' => optional($log->created_at)?->toISOString(),
            ])->values()->all(),
        ]);
    }

    private function serialize(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'userId' => $log->user_id,
            'user' => $log->user !== null ? [
                'firstName' => $log->user->first_name,
                'lastName' => $log->user->last_name,
                'email' => $log->user->email,
            ] : null,
            'action' => $log->action,
            'entityType' => $log->entity_type,
            'entityId' => $log->entity_id,
            'oldValues' => $log->old_values !== null ? json_decode($log->old_values, true) : null,
            'newValues' => $log->new_values !== null ? json_decode($log->new_values, true) : null,
            'ipAddress' => $log->ip_address,
            'userAgent' => $log->user_agent,
            'createdAt' => optional($log->created_at)?->toISOString(),
        ];
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
