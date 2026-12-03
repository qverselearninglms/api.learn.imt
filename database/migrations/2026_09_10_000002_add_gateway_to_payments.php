<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-gateway support (Credo + FCMB, switchable from the super-admin
 * end via PATCH /fees/gateway). Records which gateway a GATEWAY-method
 * Payment was actually initiated through, so verifyPayment() always
 * re-checks against the SAME gateway that payment started on - the
 * active gateway can be switched later without breaking verification of
 * payments already in flight on the previous one. Every existing
 * GATEWAY-method row predates this column and only ever went through
 * Credo, hence the backfill default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('gateway', 20)->nullable()->after('method');
        });

        DB::table('payments')->where('method', 'GATEWAY')->update(['gateway' => 'credo']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('gateway');
        });
    }
};
