<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-phase progression (2026-11-24): what a run's commit locked and changed, kept on
 * the run and on each item so the UI can show it and a reverse can undo exactly that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_runs', function (Blueprint $table) {
            $table->json('locked_semester_ids')->nullable()->after('override_count');
            $table->boolean('locked_session')->default(false)->after('locked_semester_ids');
            $table->unsignedInteger('level_adjusted_count')->default(0)->after('locked_session');
        });

        Schema::table('promotion_run_items', function (Blueprint $table) {
            $table->unsignedInteger('provisional_level_id')->nullable()->after('final_next_level_id');
            $table->boolean('level_adjusted')->default(false)->after('provisional_level_id');
            $table->json('dropped_enrollment_ids')->nullable()->after('level_adjusted');
            $table->json('cancelled_invoice_ids')->nullable()->after('dropped_enrollment_ids');
            $table->json('created_invoice_ids')->nullable()->after('cancelled_invoice_ids');
            $table->boolean('fee_adjustment_needed')->default(false)->after('created_invoice_ids');

            $table->foreign('provisional_level_id')->references('id')->on('levels')->nullOnDelete();
            $table->index('level_adjusted');
        });
    }

    public function down(): void
    {
        Schema::table('promotion_run_items', function (Blueprint $table) {
            $table->dropForeign(['provisional_level_id']);
            $table->dropIndex(['level_adjusted']);
            $table->dropColumn(['provisional_level_id', 'level_adjusted', 'dropped_enrollment_ids', 'cancelled_invoice_ids', 'created_invoice_ids', 'fee_adjustment_needed']);
        });

        Schema::table('promotion_runs', function (Blueprint $table) {
            $table->dropColumn(['locked_semester_ids', 'locked_session', 'level_adjusted_count']);
        });
    }
};
