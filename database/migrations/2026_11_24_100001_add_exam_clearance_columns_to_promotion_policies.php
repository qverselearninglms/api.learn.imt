<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two-phase progression + exam clearance (docs/two-phase-progression/SCHEMA_CHANGES.md,
 * 2026-11-24). Adds the exam-clearance policy fields and turns the prior-debt
 * registration gate off by default: the product owner decided it stays an optional
 * setting, so every existing policy row is switched off too.
 * require_published_results_before_next_semester is left in place (deprecated, ignored
 * by readiness).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_policies', function (Blueprint $table) {
            $table->boolean('exam_clearance_enabled')->default(true)->after('carryover_fee_type_id');
            $table->unsignedTinyInteger('exam_min_tuition_percent')->default(50)->after('exam_clearance_enabled');
            $table->boolean('exam_lms_lock_enabled')->default(false)->after('exam_min_tuition_percent');
        });

        // Laravel 10 needs doctrine/dbal for ->change(); a plain ALTER only touches the default.
        DB::statement('ALTER TABLE promotion_policies ALTER COLUMN block_registration_on_prior_debt SET DEFAULT 0');
        DB::table('promotion_policies')->update(['block_registration_on_prior_debt' => false]);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE promotion_policies ALTER COLUMN block_registration_on_prior_debt SET DEFAULT 1');

        Schema::table('promotion_policies', function (Blueprint $table) {
            $table->dropColumn(['exam_clearance_enabled', 'exam_min_tuition_percent', 'exam_lms_lock_enabled']);
        });
    }
};
