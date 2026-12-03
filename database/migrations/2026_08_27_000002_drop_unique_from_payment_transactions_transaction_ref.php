<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * transaction_ref legitimately repeats across a payment's lifecycle — the
 * same external reference is logged once when a payment is initiated and
 * again when it's verified (PaymentService::initiatePayment() /
 * verifyPayment()), so this column identifies which transaction a log row
 * is about, not a unique key per row. The unique constraint made every
 * single GATEWAY payment's verify-time insert fail with a duplicate-entry
 * error, since the initiate-time row already used that same reference —
 * this has been failing since the column was created, not something this
 * session's redirect work introduced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropUnique('payment_transactions_transaction_ref_unique');
            $table->index('transaction_ref');
        });
    }

    public function down(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropIndex(['transaction_ref']);
            $table->unique('transaction_ref');
        });
    }
};
