<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-10-13: test payments on the live server are allowed per gateway from
 * the portal (Payment Gateways → "Allow test payments"), replacing the need to
 * edit the server's .env (PAYMENTS_ALLOW_TEST_GATEWAY still works as an
 * override). Off by default; cleared automatically when the gateway goes live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->boolean('allow_test_payments')->default(false)->after('environment');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', fn (Blueprint $t) => $t->dropColumn('allow_test_payments'));
    }
};
