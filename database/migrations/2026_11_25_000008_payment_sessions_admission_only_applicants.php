<?php

use App\Models\Payment\Payment;
use App\Modules\Fee\Services\PaymentSessionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Payment sessions (2026-11-25, second pass): the admission-session rule is
 * for applicants only (no student record yet when they paid); a student
 * paying now pays into the active session. Works the session out again for
 * every payment the admission rule placed (never one an admin set by hand).
 * Only session_id/session_source change; safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $resolver = app(PaymentSessionResolver::class);
        $changed = 0;
        Payment::query()
            ->where(fn ($q) => $q->where('session_source', 'ADMISSION')
                ->orWhere('paid_at', '>=', now()->subDays(PaymentSessionResolver::LIVE_DAYS)->startOfDay()))
            ->where(fn ($q) => $q->whereNull('session_source')->orWhere('session_source', '!=', 'ADMIN'))
            ->orderBy('id')
            ->chunkById(500, function ($payments) use ($resolver, &$changed) {
                foreach ($payments as $payment) {
                    try {
                        [$sessionId, $source] = $resolver->resolve($payment);
                        if ($sessionId !== null && ((int) $payment->session_id !== $sessionId || $payment->session_source !== $source)) {
                            DB::table('payments')->where('id', $payment->id)->update(['session_id' => $sessionId, 'session_source' => $source]);
                            $changed++;
                        }
                    } catch (Throwable $e) {
                        Log::warning('Payment session (applicants only) skipped a payment', ['paymentId' => $payment->id, 'error' => $e->getMessage()]);
                    }
                }
            });
        Log::info('Payment sessions: admission rule now applicants only', ['payments' => $changed]);
    }

    public function down(): void
    {
        // Nothing to undo: payments:assign-sessions and the saving hook keep sessions current.
    }
};
