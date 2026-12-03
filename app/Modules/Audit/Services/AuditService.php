<?php

namespace App\Modules\Audit\Services;

use App\Models\Audit\AuditLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * audit_workflow.md. A pure leaf service — no outgoing dependencies on other
 * modules. Every other module's services call log() for significant actions.
 */
class AuditService
{
    private const VALID_ACTIONS = [
        'LOGIN', 'LOGOUT', 'CREATE', 'UPDATE', 'DELETE',
        'SYNC', 'APPROVE', 'REJECT', 'ENROLL', 'PAYMENT',
        // A48 (2026-09-25) — ACTIVATE/WAIVE were already in real use (e.g.
        // FeeTypeController::activate(), PaymentService::waiveInvoice())
        // without ever being added here; adding them here is documentation
        // only — log() itself never validates against this list (the
        // audit_logs.action column is a plain string, not a DB enum).
        'ACTIVATE', 'WAIVE',
    ];

    /**
     * @param array{
     *     userId: int,
     *     action: string,
     *     entityType: string,
     *     entityId: int,
     *     oldValues?: array|null,
     *     newValues?: array|null,
     *     ipAddress?: string|null,
     *     userAgent?: string|null,
     * } $data
     *
     * Never throws — a failure to write an audit row must not break the business
     * operation it's describing. Falls back to the technical log channel so the
     * event still surfaces somewhere.
     */
    public function log(array $data): ?AuditLog
    {
        try {
            return AuditLog::query()->create([
                'user_id' => $data['userId'],
                'action' => $data['action'],
                'entity_type' => $data['entityType'],
                'entity_id' => $data['entityId'],
                'old_values' => isset($data['oldValues']) ? json_encode($data['oldValues'], JSON_THROW_ON_ERROR) : null,
                'new_values' => isset($data['newValues']) ? json_encode($data['newValues'], JSON_THROW_ON_ERROR) : null,
                'ip_address' => $data['ipAddress'] ?? request()?->ip(),
                'user_agent' => $data['userAgent'] ?? request()?->userAgent(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::channel('stack')->error('Failed to write audit log', [
                'audit_data' => $data,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public static function isValidAction(string $action): bool
    {
        return in_array($action, self::VALID_ACTIONS, true);
    }

    /**
     * @return string[]
     */
    public static function actions(): array
    {
        return self::VALID_ACTIONS;
    }
}
