<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment routing (proposal, 2026-09-29) §5. `payments.gateway` (the
 * provider string) is kept unchanged — existing screens and
 * `GET /fees/payments/{id}/gateway-logs` still read it, and it's set at
 * initiate exactly as before. `gateway_id` is additive: which exact
 * PaymentGateway row this payment was started on, so verify/reconcile
 * always use that row's own credentials even after a later reassignment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('gateway_id')->nullable()->after('gateway');
            $table->json('split_snapshot')->nullable()->after('gateway_id');

            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->nullOnDelete();
            $table->index(['gateway_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['gateway_id']);
            $table->dropColumn(['gateway_id', 'split_snapshot']);
        });
    }
};
