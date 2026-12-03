<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gateway payment hardening (2026-10-10) — so the true status of every
 * transaction is always known and a student can't pay the same invoice twice,
 * even across network failures.
 *
 * payments:
 *  - status gains SUPERSEDED (an open attempt replaced by a newer one),
 *    REVERSED (Credo reversed a completed payment) and REVIEW (paid, but
 *    amount/currency/reference didn't match — an admin must look).
 *  - checkout_url + expires_at: an open attempt's link, reused on retry
 *    instead of creating a second payable link.
 *  - review_reason, refund_due (overpayment), is_test_mode (started on a
 *    TEST gateway — no real money moved).
 *  - paid_at becomes nullable: it was stamped when a payment STARTED; it is
 *    now set when it completes.
 * Existing duplicate open attempts (several PENDING gateway payments on one
 * invoice) are collapsed to the newest; the rest become SUPERSEDED.
 *
 * idempotency_keys: one row per (user, Idempotency-Key) on the payment
 * initiate routes, so a retried request replays the original response.
 *
 * gateway_webhook_events: every signed gateway webhook, stored before it's
 * processed and unique per (gateway, transaction, event), so each event is
 * handled exactly once and a failed one is retried by the reconcile job.
 */
return new class extends Migration
{
    private const GATEWAY_METHODS = "'GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD'";

    public function up(): void
    {
        DB::statement("ALTER TABLE payments MODIFY status ENUM('PENDING', 'COMPLETED', 'FAILED', 'REFUNDED', 'SUPERSEDED', 'REVERSED', 'REVIEW') NOT NULL DEFAULT 'PENDING'");
        DB::statement('ALTER TABLE payments MODIFY paid_at DATETIME NULL DEFAULT NULL');

        Schema::table('payments', function (Blueprint $table) {
            $table->text('checkout_url')->nullable()->after('return_url');
            $table->dateTime('expires_at')->nullable()->after('checkout_url');
            $table->string('review_reason', 60)->nullable()->after('verified_via');
            $table->boolean('refund_due')->default(false)->after('review_reason');
            $table->boolean('is_test_mode')->default(false)->after('refund_due');
            $table->index(['invoice_id', 'status']);
        });

        // Collapse existing duplicate open gateway attempts: newest stays PENDING.
        $duplicates = DB::table('payments')
            ->select('invoice_id', DB::raw('MAX(id) AS keep_id'))
            ->where('status', 'PENDING')
            ->whereRaw('method IN (' . self::GATEWAY_METHODS . ')')
            ->groupBy('invoice_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();
        foreach ($duplicates as $dup) {
            DB::table('payments')
                ->where('invoice_id', $dup->invoice_id)
                ->where('status', 'PENDING')
                ->whereRaw('method IN (' . self::GATEWAY_METHODS . ')')
                ->where('id', '!=', $dup->keep_id)
                ->update(['status' => 'SUPERSEDED', 'review_reason' => 'SUPERSEDED_BY_MIGRATION']);
        }

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('key', 100);
            $table->string('route', 150);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable(); // null = still processing
            $table->json('response_body')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('completed_at')->nullable();

            $table->unique(['user_id', 'key']);
            $table->index('created_at');
        });

        Schema::create('gateway_webhook_events', function (Blueprint $table) {
            $table->increments('id');
            $table->string('gateway', 20);
            $table->unsignedInteger('payment_gateway_id')->nullable();
            $table->string('event_type', 80);
            $table->string('transaction_ref', 100); // gateway's own ref, else our reference
            $table->string('business_ref', 100)->nullable(); // our reference
            $table->unsignedInteger('payment_id')->nullable();
            $table->json('payload');
            $table->enum('status', ['RECEIVED', 'PROCESSED', 'FAILED', 'IGNORED', 'UNMATCHED'])->default('RECEIVED');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->dateTime('received_at')->useCurrent();
            $table->dateTime('processed_at')->nullable();

            $table->unique(['gateway', 'transaction_ref', 'event_type'], 'gateway_webhook_events_dedupe');
            $table->index(['status', 'received_at']);
            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_webhook_events');
        Schema::dropIfExists('idempotency_keys');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['invoice_id', 'status']);
            $table->dropColumn(['checkout_url', 'expires_at', 'review_reason', 'refund_due', 'is_test_mode']);
        });

        DB::table('payments')->whereIn('status', ['SUPERSEDED', 'REVIEW'])->update(['status' => 'FAILED']);
        DB::table('payments')->where('status', 'REVERSED')->update(['status' => 'REFUNDED']);
        DB::statement("ALTER TABLE payments MODIFY status ENUM('PENDING', 'COMPLETED', 'FAILED', 'REFUNDED') NOT NULL DEFAULT 'PENDING'");
        DB::table('payments')->whereNull('paid_at')->update(['paid_at' => DB::raw('created_at')]);
        DB::statement('ALTER TABLE payments MODIFY paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }
};
