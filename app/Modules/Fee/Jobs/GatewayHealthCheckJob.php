<?php

namespace App\Modules\Fee\Jobs;

use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Services\GatewayAssignmentService;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Payment routing (proposal, 2026-09-29) §4 (automation table) — scheduled
 * every 5 minutes (Console\Kernel). Checks every enabled, server-supported
 * gateway the same cheap authenticated way as POST /test, then applies
 * auto-failover transitions.
 *
 * Q-PR-6 (open question, decided here): this requires **2 consecutive**
 * failed checks before flipping (not 1), to avoid flapping a whole major
 * program's payments over a single transient timeout — a default choice,
 * not a confirmed business decision; change the threshold in
 * shouldFlip()/shouldRestore() below if the client wants 1 or 3.
 */
class GatewayHealthCheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const FLIP_THRESHOLD = 2;
    private const RESTORE_THRESHOLD = 3; // README §4: "After 3 consecutive OK checks on the primary it flips back."

    public function __construct()
    {
    }

    public function handle(PaymentGatewayAdminService $admin, GatewayAssignmentService $assignments, NotificationService $notification): void
    {
        $gateways = PaymentGateway::query()->where('is_enabled', true)->get()->filter(fn (PaymentGateway $g) => $g->isServerSupported());

        foreach ($gateways as $gateway) {
            try {
                $admin->checkHealth($gateway);
            } catch (\Throwable $e) {
                Log::warning('Gateway health check failed to run', ['gatewayId' => $gateway->id, 'error' => $e->getMessage()]);
            }
        }

        $this->applyFailoverTransitions($assignments, $notification);
    }

    private function applyFailoverTransitions(GatewayAssignmentService $assignments, NotificationService $notification): void
    {
        $rows = MajorProgramGatewayAssignment::query()->where('auto_failover', true)->whereNotNull('fallback_gateway_id')->with(['gateway', 'fallbackGateway'])->get();

        foreach ($rows as $row) {
            $primary = $row->gateway;
            $fallback = $row->fallbackGateway;
            if ($primary === null || $fallback === null) {
                continue;
            }

            if (! $row->failover_active && $primary->consecutive_failed >= self::FLIP_THRESHOLD && $fallback->health_status !== 'FAILED') {
                $row->update(['failover_active' => true]);
                $assignments->writeHistory($row->major_program_id, $primary->id, $fallback->id, "Automatic failover: {$primary->display_name} health check failed ({$primary->health_message})", 'AUTO_FAILOVER', null);
                $this->notifySuperAdmins($notification, "Payment gateway auto-failover: {$primary->display_name} -> {$fallback->display_name}" . $this->programLabel($row));
            } elseif ($row->failover_active && $primary->consecutive_ok >= self::RESTORE_THRESHOLD) {
                $row->update(['failover_active' => false]);
                $assignments->writeHistory($row->major_program_id, $fallback->id, $primary->id, "Automatic restore: {$primary->display_name} passed {$primary->consecutive_ok} consecutive health checks", 'AUTO_FAILOVER', null);
                $this->notifySuperAdmins($notification, "Payment gateway restored: {$primary->display_name}" . $this->programLabel($row));
            }
        }
    }

    private function programLabel(MajorProgramGatewayAssignment $row): string
    {
        return $row->major_program_id === null ? ' (institution default)' : " ({$row->majorProgram?->name})";
    }

    private function notifySuperAdmins(NotificationService $notification, string $body): void
    {
        $superAdmins = \App\Models\User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->get();
        foreach ($superAdmins as $admin) {
            try {
                $notification->send(['userId' => $admin->id, 'channel' => 'IN_APP', 'subject' => 'Payment gateway routing changed automatically', 'body' => $body], $admin);
            } catch (\Throwable $e) {
                Log::warning('Auto-failover notification failed', ['adminId' => $admin->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
