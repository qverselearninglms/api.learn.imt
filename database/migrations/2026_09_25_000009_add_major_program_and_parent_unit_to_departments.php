<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BACKEND_DEVIATIONS A25: a Department can attach directly to a Major Program
 * (no Faculty layer), mirroring Program's departmentId/parentAcademicUnitId pair
 * and Faculty.majorProgramId. Additive; faculty_id was already nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('faculty_id');
            $table->unsignedInteger('parent_academic_unit_id')->nullable()->after('major_program_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->foreign('parent_academic_unit_id')->references('id')->on('academic_units')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropForeign(['parent_academic_unit_id']);
            $table->dropColumn(['major_program_id', 'parent_academic_unit_id']);
        });
    }
};
