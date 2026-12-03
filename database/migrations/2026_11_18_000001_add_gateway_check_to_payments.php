<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment checks (2026-11-18): the result of asking the gateway (Credo live)
 * about each recorded payment, so test payments, unknown references and
 * amount mismatches can be found and handled by an admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // CONFIRMED | AMOUNT_MISMATCH | NOT_PAID | NOT_FOUND | ERROR | NOT_CHECKABLE
            $table->string('gateway_check_status', 20)->nullable()->index();
            $table->string('gateway_check_message', 500)->nullable();
            $table->decimal('gateway_check_amount', 12, 2)->nullable();
            $table->dateTime('gateway_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['gateway_check_status']);
            $table->dropColumn(['gateway_check_status', 'gateway_check_message', 'gateway_check_amount', 'gateway_checked_at']);
        });
    }
};
