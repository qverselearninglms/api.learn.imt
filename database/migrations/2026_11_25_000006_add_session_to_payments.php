<?php

use App\Models\Payment\Payment;
use App\Modules\Fee\Services\PaymentSessionResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The academic session each payment belongs to (2026-11-25): the session
 * whose dates contain the payment date (else the invoice's). session_source
 * says how it was found: PAYMENT_DATE, INVOICE, or ADMIN (set by hand).
 *
 * Adds two nullable columns and fills them for existing payments (only rows
 * still empty, so running it again changes nothing). Payment amounts,
 * statuses and invoices are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'session_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->unsignedInteger('session_id')->nullable();
                $table->string('session_source', 20)->nullable();
                $table->foreign('session_id')->references('id')->on('academic_sessions')->nullOnDelete();
                $table->index('session_id');
            });
        }

        $resolver = app(PaymentSessionResolver::class);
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
                    Log::warning('Payment session backfill skipped a payment', ['paymentId' => $payment->id, 'error' => $e->getMessage()]);
                }
            }
        });
        Log::info('Payment sessions filled', ['payments' => $filled]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('payments', 'session_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropForeign(['session_id']);
                $table->dropIndex(['session_id']);
                $table->dropColumn(['session_id', 'session_source']);
            });
        }
    }
};
