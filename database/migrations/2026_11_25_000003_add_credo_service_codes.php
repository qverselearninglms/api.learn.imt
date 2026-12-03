<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credo service codes (2026-11-25). Credo's "Service ID" (serviceCode on
 * /transaction/initialize) tags a payment with the service it is for; the
 * portal never sent one, so every Credo transaction showed "--".
 *
 * fee_types.credo_service_code: a fee type's own Service ID (optional; the
 *   Credo gateway's default Service ID is used otherwise).
 * payments.gateway_service_code: the Service ID a payment was sent with,
 *   for reconciliation with Credo's dashboard.
 *
 * Two nullable columns; no row is touched. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fee_types', 'credo_service_code')) {
            Schema::table('fee_types', fn (Blueprint $t) => $t->string('credo_service_code', 40)->nullable());
        }
        if (! Schema::hasColumn('payments', 'gateway_service_code')) {
            Schema::table('payments', fn (Blueprint $t) => $t->string('gateway_service_code', 40)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fee_types', 'credo_service_code')) {
            Schema::table('fee_types', fn (Blueprint $t) => $t->dropColumn('credo_service_code'));
        }
        if (Schema::hasColumn('payments', 'gateway_service_code')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('gateway_service_code'));
        }
    }
};
