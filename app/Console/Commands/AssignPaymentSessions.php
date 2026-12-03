<?php

namespace App\Console\Commands;

use App\Models\Payment\Payment;
use App\Modules\Fee\Services\PaymentSessionResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Payment sessions (2026-11-25): fills the session of payments that have
 * none (the session their date falls in, else their invoice's). Payments
 * saved through the model get one automatically; this catches rows written
 * directly (old-portal imports) and payments made before any session
 * covered their date. Runs daily; changes nothing else.
 */
class AssignPaymentSessions extends Command
{
    protected $signature = 'payments:assign-sessions';

    protected $description = 'Give every payment without one the academic session its date falls in (else its invoice\'s)';

    public function handle(PaymentSessionResolver $resolver): int
    {
        $filled = 0;
        Payment::query()->whereNull('session_id')->orderBy('id')->chunkById(500, function ($payments) use ($resolver, &$filled) {
            foreach ($payments as $payment) {
                try {
                    [$sessionId, $source] = $resolver->resolve($payment);
                    if ($sessionId !== null) {
                        DB::table('payments')->where('id', $payment->id)->update(['session_id' => $sessionId, 'session_source' => $source]);
                        $filled++;
                    }
                } catch (Throwable $e) {
                    $this->warn("Payment {$payment->id}: {$e->getMessage()}");
                }
            }
        });
        $this->info("$filled payment(s) given a session.");

        return self::SUCCESS;
    }
}
