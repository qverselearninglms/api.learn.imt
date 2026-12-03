<?php

use App\Models\Payment\Payment;
use App\Modules\Fee\Services\PaymentSessionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Payment sessions follow admission (2026-11-25): an incoming student's
 * application and acceptance fees, and tuition paid before their admission
 * session ends, belong to the session they are admitted into, not the
 * session the payment date falls in. Works the session out again for those
 * payments (never one an admin set by hand). Only session_id/session_source
 * change; safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $resolver = app(PaymentSessionResolver::class);
        $changed = 0;
        Payment::query()
            ->where(fn ($q) => $q->whereNull('session_source')->orWhere('session_source', '!=', 'ADMIN'))
            ->whereIn('invoice_id', DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
                ->whereIn('fee_types.category', PaymentSessionResolver::ADMISSION_FEES)->select('invoices.id'))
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
                        Log::warning('Payment session (admission) skipped a payment', ['paymentId' => $payment->id, 'error' => $e->getMessage()]);
                    }
                }
            });
        Log::info('Payment sessions now follow admission', ['payments' => $changed]);
    }

    public function down(): void
    {
        // Nothing to undo: payments:assign-sessions and the saving hook keep sessions current.
    }
};
