<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, SCHEMA_CHANGES.md §3. grade_scales
 * was one global A/B/C/D/F table — can't hold a WAEC 9-point scale
 * alongside the existing 5-point GPA scale at the same time, since both
 * would collide on the global-unique `grade` column ("A" in one scheme,
 * "A1" in the other, but a plain "A" grade in a future scheme would
 * clash). grading_scheme_id is nullable: existing rows stay
 * grading_scheme_id = null and keep matching exactly as before — this
 * migration doesn't touch any existing row's meaning, only what's
 * allowed to be added going forward.
 *
 * grade_point is loosened to nullable here (SCHEMA_CHANGES.md's own note
 * permits this — "no knock-on effect since Grade.gradePoint is already
 * nullable") since a SIMPLE_AVERAGE/PASS_FAIL scale's grade_scales rows
 * genuinely have no GPA point value, and a placeholder 0 would be
 * indistinguishable from a real F.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grade_scales', function (Blueprint $table) {
            $table->dropUnique(['grade']);
            $table->unsignedInteger('grading_scheme_id')->nullable()->after('id');
        });

        Schema::table('grade_scales', function (Blueprint $table) {
            $table->decimal('grade_point', 3, 2)->nullable()->change();
        });

        Schema::table('grade_scales', function (Blueprint $table) {
            $table->foreign('grading_scheme_id')->references('id')->on('grading_schemes')->cascadeOnDelete();
            $table->unique(['grading_scheme_id', 'grade']);
        });
    }

    public function down(): void
    {
        Schema::table('grade_scales', function (Blueprint $table) {
            $table->dropForeign(['grading_scheme_id']);
            $table->dropUnique(['grading_scheme_id', 'grade']);
            $table->dropColumn('grading_scheme_id');
        });

        Schema::table('grade_scales', function (Blueprint $table) {
            $table->decimal('grade_point', 3, 2)->nullable(false)->change();
            $table->unique('grade');
        });
    }
};
