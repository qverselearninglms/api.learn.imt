<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revert a legacy migration run (2026-11-12). Every row a live run inserts
 * is recorded here, so a revert deletes exactly what that run created and
 * never a record it only reused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_run_records', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('run_id');
            $table->string('new_table', 64);
            $table->unsignedBigInteger('new_id');
            $table->dateTime('created_at')->useCurrent();

            $table->index('run_id');
            $table->index(['new_table', 'new_id']);
        });

        Schema::table('legacy_migration_runs', function (Blueprint $table) {
            $table->boolean('records_tracked')->default(false)->after('dry_run');
            $table->dateTime('reverted_at')->nullable();
            $table->unsignedInteger('reverted_by')->nullable();
            $table->json('revert_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('legacy_migration_runs', function (Blueprint $table) {
            $table->dropColumn(['records_tracked', 'reverted_at', 'reverted_by', 'revert_summary']);
        });
        Schema::dropIfExists('legacy_run_records');
    }
};
