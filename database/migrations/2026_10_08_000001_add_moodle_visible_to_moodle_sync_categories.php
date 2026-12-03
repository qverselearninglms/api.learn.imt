<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moodle category visibility (2026-10-08). "Pull All from Moodle" stores
 * EVERY Moodle category — hidden ones included, so mappings, parent links
 * and reconcile stay complete — but the admin Categories screen only lists
 * the ones visible in Moodle. This column records that visibility on each
 * pull. Defaults to true so rows pulled before this existed stay listed
 * until the next pull refreshes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->boolean('moodle_visible')->default(true)->after('needs_mapping');
        });
    }

    public function down(): void
    {
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropColumn('moodle_visible');
        });
    }
};
