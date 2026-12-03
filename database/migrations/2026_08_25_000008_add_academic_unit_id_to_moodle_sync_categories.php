<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, SCHEMA_CHANGES.md §3 /
 * portal-laravel.zip's install order §4-6. Additive-only half of the
 * moodle_sync_categories breaking change: adds academic_unit_id
 * (nullable for now) and needs_mapping (api-v2.md's "pulled from Moodle
 * with no resolvable idnumber" flag) alongside the legacy entity_type/
 * entity_id columns, which stay in place until the very next migration
 * has backfilled every row and can safely drop them. Split into two
 * migrations rather than one so a failure partway through data backfill
 * never leaves this table mid-alteration with data unaccounted for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->unsignedInteger('academic_unit_id')->nullable()->after('id');
            $table->boolean('needs_mapping')->default(false)->after('sync_direction');

            $table->foreign('academic_unit_id')->references('id')->on('academic_units')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropForeign(['academic_unit_id']);
            $table->dropColumn(['academic_unit_id', 'needs_mapping']);
        });
    }
};
