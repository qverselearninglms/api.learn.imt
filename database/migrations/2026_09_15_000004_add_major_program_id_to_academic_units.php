<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A18, "Backend Work Still Needed" (2026-09-15) — AcademicUnit gains a
 * sixth mirror-node backing FK, major_program_id, so a MajorProgram can
 * get its own root node in the generic tree the same way Faculty/
 * Department/Program/Level/Semester already do (README.md §4.E's
 * original design). Unique like faculty/department/program/semester
 * (one mirror node per major program — a MajorProgram root is a
 * singleton, same reasoning), cascadeOnDelete like the rest of the
 * family.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_units', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->unique()->after('semester_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
        });

        // Idempotent, same pattern as 2026_09_12_000001's base-type seed —
        // this codebase already has this row (created ad hoc via
        // POST /unit-types during earlier testing), but a fresh install
        // needs it seeded explicitly, same as FACULTY/DEPARTMENT/etc.
        if (! DB::table('academic_unit_types')->where('code', 'MAJOR_PROGRAM')->exists()) {
            DB::table('academic_unit_types')->insert([
                'code' => 'MAJOR_PROGRAM',
                'label' => 'Major Program',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('academic_units', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
