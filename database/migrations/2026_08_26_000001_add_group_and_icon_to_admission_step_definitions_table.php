<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * admission_step_registry_workflow.md "Status (2026-08-26)" — the live
 * deployment has neither a `group` column (so `?group=PROCESS|FORM` is a
 * silent no-op) nor an `icon` column (silently dropped on write, never
 * returned on read). Adds both. `group` defaults to 'FORM' so the 8
 * existing rows (all FORM-shaped per the same doc) don't need a separate
 * backfill step before the column can go NOT NULL — the following data
 * migration then renames those rows to their real keys anyway.
 *
 * Uniqueness moves from a bare `step_key` global unique to `(group,
 * step_key)`, matching the doc's `@@unique([group, key])` — a PROCESS
 * step and a FORM step are free to reuse the same key text (they won't in
 * practice, per the seeded set, but nothing should force global
 * uniqueness across two conceptually separate lists).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->enum('group', ['PROCESS', 'FORM'])->default('FORM')->after('id');
            $table->string('icon', 50)->nullable()->after('description');
        });

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropUnique('admission_step_definitions_step_key_unique');
            $table->unique(['group', 'step_key']);
            $table->index('group');
        });
    }

    public function down(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropUnique(['group', 'step_key']);
            $table->dropIndex(['group']);
            $table->unique('step_key');
        });

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropColumn(['group', 'icon']);
        });
    }
};
