<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-10-27: every payment keeps the gateway's own answer — its response
 * code and message (e.g. TransactPay PG04 "Transaction failed: card was
 * declined, please try with another card") — so the payer and the bursary
 * see exactly why a payment failed or is still waiting, instead of a
 * generic "not completed" (production PAY-2026-000004-SUB7S0).
 *
 * Backfills payments that already settled from the gateway payload stored
 * on their latest verify log. Only fills empty columns, so re-running it
 * changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'gateway_response_code')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('gateway_response_code', 50)->nullable()->after('gateway_transaction_id');
                $table->string('gateway_response_message', 500)->nullable()->after('gateway_response_code');
            });
        }

        $logs = DB::table('payment_gateway_logs')
            ->whereIn('event_type', ['VERIFY_FAILED', 'VERIFY_STILL_PENDING', 'VERIFY_SUCCEEDED', 'VERIFY_FLAGGED_FOR_REVIEW'])
            ->whereNotNull('payment_id')->whereNotNull('payload')
            ->orderBy('id')
            ->get(['payment_id', 'payload']);

        // Later logs overwrite earlier ones: each payment keeps its latest answer.
        $latest = [];
        foreach ($logs as $log) {
            $payload = json_decode((string) $log->payload, true);
            if (! is_array($payload)) {
                continue;
            }
            $attempt = is_array($payload['orderPayments'] ?? null) && $payload['orderPayments'] !== [] ? end($payload['orderPayments']) : [];
            $code = $payload['paymentResponseCode'] ?? $attempt['responseCode'] ?? (isset($payload['status']) && is_numeric($payload['status']) ? $payload['status'] : null);
            $message = $payload['paymentResponseMessage'] ?? $attempt['responseMessage'] ?? $payload['statusMessage'] ?? $payload['message'] ?? null;
            if ($code !== null || $message !== null) {
                $latest[$log->payment_id] = [
                    'gateway_response_code' => $code !== null ? mb_substr((string) $code, 0, 50) : null,
                    'gateway_response_message' => $message !== null ? mb_substr((string) $message, 0, 500) : null,
                ];
            }
        }

        foreach ($latest as $paymentId => $values) {
            DB::table('payments')->where('id', $paymentId)
                ->whereNull('gateway_response_code')->whereNull('gateway_response_message')
                ->update($values);
        }
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['gateway_response_code', 'gateway_response_message']));
    }
};
