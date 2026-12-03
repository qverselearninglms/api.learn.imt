<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A run limited to selected people (2026-11-13): started from the LMS pull's
 * skipped list or an uploaded action sheet. scope = {emails: [...],
 * steps: [...], label: "..."}; null = the whole step, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('legacy_migration_runs', 'scope')) {
            Schema::table('legacy_migration_runs', function (Blueprint $table) {
                $table->json('scope')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('legacy_migration_runs', 'scope')) {
            Schema::table('legacy_migration_runs', function (Blueprint $table) {
                $table->dropColumn('scope');
            });
        }
    }
};
