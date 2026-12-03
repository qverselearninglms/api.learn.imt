<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credo's own transaction id for a GATEWAY payment (data.transRef from
 * verifyTransaction()) — distinct from payments.reference_number, which is
 * the merchant reference *we* generated and handed to Credo at initiate
 * time, not what Credo itself calls the transaction. Populated at verify
 * time in PaymentService::verifyPayment(); nullable since it isn't known
 * until then, and non-GATEWAY payments never have one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway_transaction_id', 100)->nullable()->after('reference_number');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('gateway_transaction_id');
        });
    }
};
