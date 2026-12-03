<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B26 — "Missing grades at promotion" (sandbox/session-promotion API_CONTRACTS.md,
 * missing-grades-2026-09-28.zip). Records the admin's choice, made once at run
 * creation, on whether a GRADES_MISSING blocker is carried forward as
 * MISSING_GRADE carryovers instead of refusing the run. Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_runs', function (Blueprint $table) {
            $table->enum('missing_grades', ['CARRYOVER'])->nullable()->after('target_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('promotion_runs', function (Blueprint $table) {
            $table->dropColumn('missing_grades');
        });
    }
};
