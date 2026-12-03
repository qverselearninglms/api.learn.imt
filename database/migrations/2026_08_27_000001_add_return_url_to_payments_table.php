<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The caller's real originating page (e.g. wherever in the dashboard the
 * user clicked "pay"), captured at initiate time so the post-payment
 * backend callback (PaymentController::callback()) can send the browser
 * back there instead of a single fixed landing page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('return_url', 2048)->nullable()->after('reference_number');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('return_url');
        });
    }
};
