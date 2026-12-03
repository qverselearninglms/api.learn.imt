<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moodle Sync Reconcile & Reset, SCHEMA_CHANGES.md §1-2. New SyncStatus
 * value REMOVED_IN_MOODLE (the Moodle record this mapping points at no
 * longer exists) on the three reconcilable mapping tables only —
 * categories, courses, users. Every existing row keeps its current value;
 * MySQL enum ALTER is additive-only here (no existing value removed), so
 * this is safe with rows present. Doctrine DBAL isn't installed (same
 * constraint noted in earlier migrations), so raw SQL rather than
 * Blueprint::change().
 */
return new class extends Migration
{
    private const TABLES = ['moodle_sync_categories', 'moodle_sync_users', 'moodle_sync_courses'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} MODIFY sync_status ENUM('PENDING', 'SYNCED', 'FAILED', 'STALE', 'REMOVED_IN_MOODLE') NOT NULL DEFAULT 'PENDING'");

            Schema::table($table, function (Blueprint $t) {
                $t->dateTime('removed_in_moodle_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('removed_in_moodle_at');
            });

            DB::statement("ALTER TABLE {$table} MODIFY sync_status ENUM('PENDING', 'SYNCED', 'FAILED', 'STALE') NOT NULL DEFAULT 'PENDING'");
        }
    }
};
