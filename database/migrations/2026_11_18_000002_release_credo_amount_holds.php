<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Credo verify reports amounts in naira, but they were divided by 100
 * (2026-11-18), so every real Credo payment looked like ₦1 and was held as
 * REVIEW / AMOUNT_MISMATCH. Those holds go back to PENDING so the next check
 * (payer's "Check again", the reconcile job, or Payment checks) verifies them
 * again with the right amount. A real underpayment is held again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('payments')
            ->where('status', 'REVIEW')->where('review_reason', 'AMOUNT_MISMATCH')
            ->whereRaw('UPPER(gateway) = ?', ['CREDO'])
            ->pluck('id');

        foreach ($ids as $id) {
            DB::table('payments')->where('id', $id)->update([
                'status' => 'PENDING', 'review_reason' => null,
                'gateway_check_status' => null, 'gateway_check_message' => null,
                'gateway_check_amount' => null, 'gateway_checked_at' => null,
            ]);
            DB::table('payment_gateway_logs')->insert([
                'payment_id' => $id, 'gateway' => 'CREDO', 'event_type' => 'REVIEW_RELEASED',
                'source' => 'migration',
                'message' => 'Held as AMOUNT_MISMATCH because Credo naira amounts were divided by 100; back to PENDING to be verified again.',
                'created_at' => now(),
            ]);
        }

        // Payment checks that compared against the wrong (÷100) amount.
        DB::table('payments')->where('gateway_check_status', 'AMOUNT_MISMATCH')->update([
            'gateway_check_status' => null, 'gateway_check_message' => null,
            'gateway_check_amount' => null, 'gateway_checked_at' => null,
        ]);
    }

    public function down(): void
    {
    }
};
