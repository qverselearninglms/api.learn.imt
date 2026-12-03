<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instance reset (proposal, 2026-10-05) §2 — answers TABLE_AUDIT.md Q5. The
 * push flows look a Moodle user up by email / a course up by shortname
 * before creating one, so a PUSH row may point at an entity that already
 * existed and was only linked. Without this flag the reset can't tell a
 * portal-created Moodle entity (safe to delete) from one it only linked
 * (unlink only). NULL on every pre-existing row — honest: the information
 * was never recorded for them, so the reset falls back to sync_direction
 * (PUSH = delete, PULL/BIDIRECTIONAL = unlink) for those, same as before
 * this column existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_sync_users', function (Blueprint $table) {
            $table->boolean('created_in_moodle')->nullable()->after('sync_direction');
        });
        Schema::table('moodle_sync_courses', function (Blueprint $table) {
            $table->boolean('created_in_moodle')->nullable()->after('sync_direction');
        });
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->boolean('created_in_moodle')->nullable()->after('sync_direction');
        });
    }

    public function down(): void
    {
        Schema::table('moodle_sync_users', function (Blueprint $table) {
            $table->dropColumn('created_in_moodle');
        });
        Schema::table('moodle_sync_courses', function (Blueprint $table) {
            $table->dropColumn('created_in_moodle');
        });
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropColumn('created_in_moodle');
        });
    }
};
