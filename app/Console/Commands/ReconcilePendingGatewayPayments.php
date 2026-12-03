<?php

namespace App\Console\Commands;

use App\Models\Payment\GatewayWebhookEvent;
use App\Models\Payment\IdempotencyKey;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentReconcileRun;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The safety net that keeps every gateway payment's status true even when
 * the webhook and the payer's browser both fail (production 2026-09-04: a
 * stale business code made every webhook 401, and payers who closed the tab
 * had nothing left to trigger a re-check). Runs every 5 minutes.
 *
 * Each run (compare-then-write since 2026-10-13):
 *  1. Picks every gateway payment that can still change — open (PENDING,
 *     last 7 days), FAILED/SUPERSEDED in the last 48 hours (a late success
 *     still completes them) — plus every COMPLETED one touched since the
 *     last successful run (confirmed against the gateway once).
 *  2. For each, asks the gateway for its true status and compares it with
 *     ours (PaymentService::reconcilePayment): same → nothing is written;
 *     different → our row is corrected through the normal locked verify path.
 *     So a run that finds nothing new writes nothing but its own run row, and
 *     repeating a run never changes the result (idempotent).
 *  3. Retries webhook events whose processing FAILED.
 *  4. Prunes Idempotency-Key records older than 24 hours.
 * Every run is recorded in payment_reconcile_runs (window, counts, errors);
 * its start time is the next run's "since last run" watermark. A lock stops
 * two runs overlapping (cron + a manual run). One payment's failure is
 * logged and skipped, never stops the sweep.
 */
class ReconcilePendingGatewayPayments extends Command
{
    protected $signature = 'payments:reconcile-pending';

    protected $description = 'Compare open and recently changed gateway payments with the gateway and correct only those that differ';

    /** Re-checks the previous window's edge too, so nothing slips between runs. */
    private const WINDOW_OVERLAP_MINUTES = 2;

    public function handle(PaymentService $payments): int
    {
        $lock = Cache::lock('payments:reconcile-pending', 600);
        if (! $lock->get()) {
            $this->warn('Another reconcile run is in progress; skipping.');

            return self::SUCCESS;
        }

        try {
            return $this->reconcile($payments);
        } finally {
            $lock->release();
        }
    }

    private function reconcile(PaymentService $payments): int
    {
        $lastStart = PaymentReconcileRun::query()->where('status', 'DONE')->max('started_at');
        $windowFrom = $lastStart !== null
            ? \Illuminate\Support\Carbon::parse($lastStart)->subMinutes(self::WINDOW_OVERLAP_MINUTES)
            : now()->subDay();

        $run = PaymentReconcileRun::query()->create(['started_at' => now(), 'window_from' => $windowFrom, 'status' => 'RUNNING']);
        $counts = ['checked' => 0, 'changed' => 0, 'unchanged' => 0, 'discrepancies' => 0, 'errors' => 0];

        try {
            $candidates = Payment::query()
                ->whereIn('method', Payment::GATEWAY_METHODS)
                ->where(fn ($q) => $q
                    ->where(fn ($q2) => $q2->where('status', 'PENDING')->where('created_at', '>', now()->subDays(7)))
                    ->orWhere(fn ($q2) => $q2->whereIn('status', ['FAILED', 'SUPERSEDED'])->where('updated_at', '>', now()->subHours(48)))
                    ->orWhere(fn ($q2) => $q2->where('status', 'COMPLETED')->where('updated_at', '>=', $windowFrom)))
                ->orderBy('id')
                ->get();

            $this->info("Reconciling {$candidates->count()} gateway payment(s) (window from {$windowFrom->toDateTimeString()})...");

            foreach ($candidates as $payment) {
                try {
                    $outcome = $payments->reconcilePayment($payment);
                    $counts['checked']++;
                    match ($outcome['result']) {
                        'changed' => $counts['changed']++,
                        'discrepancy' => $counts['discrepancies']++,
                        default => $counts['unchanged']++,
                    };
                    $this->line("  {$payment->reference_number}: {$outcome['from']} -> {$outcome['to']} (gateway: " . ($outcome['gateway'] ?? '-') . ", {$outcome['result']})");
                } catch (Throwable $e) {
                    $counts['errors']++;
                    Log::channel('payments')->warning('Scheduled payment reconciliation failed for one payment', ['paymentId' => $payment->id, 'reference' => $payment->reference_number, 'error' => $e->getMessage()]);
                    $this->error("  {$payment->reference_number}: reconciliation failed - {$e->getMessage()}");
                }
            }

            $retried = $this->retryFailedWebhookEvents($payments);
            $pruned = IdempotencyKey::query()->where('created_at', '<', now()->subDay())->delete();

            $run->update($counts + ['webhook_events_retried' => $retried, 'status' => 'DONE', 'finished_at' => now()]);
            Log::channel('payments')->info('Payment reconciliation run finished', $counts + ['runId' => $run->id, 'webhookEventsRetried' => $retried, 'idempotencyKeysPruned' => $pruned]);
            $this->info("Done: {$counts['checked']} checked, {$counts['changed']} changed, {$counts['unchanged']} unchanged, {$counts['discrepancies']} discrepancies, {$counts['errors']} errors; {$retried} webhook event(s) retried; {$pruned} idempotency key(s) pruned.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            // The watermark only advances on DONE runs, so the next run
            // re-covers this window.
            $run->update($counts + ['status' => 'FAILED', 'finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::channel('payments')->error('Payment reconciliation run failed', ['runId' => $run->id, 'error' => $e->getMessage()]);
            $this->error("Run failed: {$e->getMessage()}");

            return self::FAILURE;
        }
    }

    private function retryFailedWebhookEvents(PaymentService $payments): int
    {
        $retried = 0;
        $failedEvents = GatewayWebhookEvent::query()->where('status', 'FAILED')->where('attempts', '<', 20)->whereNotNull('payment_id')->orderBy('id')->limit(50)->get();
        foreach ($failedEvents as $event) {
            $payment = Payment::query()->find($event->payment_id);
            if ($payment === null) {
                continue;
            }
            try {
                $payments->processWebhookEvent($event, $payment);
                $retried++;
            } catch (Throwable $e) {
                $event->update(['attempts' => $event->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
                Log::channel('payments')->warning('Retry of a failed webhook event failed again', ['inboxId' => $event->id, 'paymentId' => $payment->id, 'error' => $e->getMessage()]);
            }
        }

        return $retried;
    }
}
