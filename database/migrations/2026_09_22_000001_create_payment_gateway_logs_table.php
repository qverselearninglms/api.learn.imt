<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Direct request, 2026-09-22: "I want to be sure we have the webhook
 * configured perfectly. I want our payments table to show all the logs
 * about a payment, everything... showing the interaction pattern, so
 * we're sure the webhook is working before i revert to the fcmb guys."
 *
 * PaymentTransaction (payment_transactions) already exists, but only ever
 * records a resolved verify *result* against an already-known Payment
 * (amount/status/gateway_response as one text blob) — it can't represent
 * "a webhook call arrived but its signature was rejected" (no Payment
 * ever gets resolved in that case), "a webhook call arrived for a
 * reference nobody recognizes," or the raw request itself (headers,
 * exact payload) needed to actually debug something with FCMB's own
 * team. This is a separate, purpose-built event log rather than a
 * retrofit of that table, specifically so nothing about the existing,
 * already-correct payment-verification code path has to change to get
 * this — every new call site below is additive logging only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateway_logs', function (Blueprint $table) {
            $table->increments('id');
            // Nullable — a webhook call with a rejected signature, an
            // unrecognized payload, or a reference that matches no real
            // Payment never gets this far; the whole point is to still
            // record that the call happened.
            $table->unsignedInteger('payment_id')->nullable();
            $table->string('gateway', 20)->nullable();
            $table->string('event_type', 40);
            // Who/what triggered this: the gateway calling us on its own
            // (webhook), the applicant's browser being redirected back
            // (redirect), an authenticated user's own verify click
            // (manual), or an admin/system-triggered reconciliation check
            // (system).
            $table->string('source', 20);
            $table->string('reference_number', 100)->nullable();
            $table->string('gateway_transaction_id', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            // The raw request/response — exact webhook body, headers of
            // interest, or the gateway's verify response. This is the
            // part a generic status column can't give back once it's
            // gone; needed for real back-and-forth with FCMB's team.
            $table->json('payload')->nullable();
            $table->text('message')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
            $table->index('payment_id');
            $table->index('reference_number');
            $table->index('event_type');
            $table->index('created_at');
        });

        Schema::table('payments', function (Blueprint $table) {
            // First time ANY webhook call was matched to this specific
            // payment, regardless of whether it ultimately succeeded —
            // the single clearest "did the gateway's webhook ever reach
            // us for this payment at all" signal, answerable with one
            // column read instead of a log search.
            $table->dateTime('webhook_received_at')->nullable()->after('verified_at');
            // How this payment actually reached COMPLETED: 'webhook' (the
            // gateway told us on its own), 'redirect' (the applicant's
            // browser came back and we re-verified), 'manual' (someone
            // clicked verify), or 'system' (a scheduled reconciliation
            // check). Null until verified.
            $table->string('verified_via', 20)->nullable()->after('webhook_received_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['webhook_received_at', 'verified_via']);
        });

        Schema::dropIfExists('payment_gateway_logs');
    }
};
