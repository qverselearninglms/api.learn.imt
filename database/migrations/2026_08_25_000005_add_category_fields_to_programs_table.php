<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §2. Loosens
 * departments.faculty_id and programs.department_id to nullable (a
 * secondary school's "Program" can anchor under a pure AcademicUnit
 * structural node instead of a real Department — see academic_units),
 * and adds Program's three new columns: program_category (drives the
 * grading engine + course-code validation), parent_academic_unit_id
 * (required only when department_id is null), and grading_scheme_id
 * (null = institution default GPA scheme, today's behavior unchanged).
 *
 * Existing FK constraints must be dropped before Doctrine DBAL can widen
 * the column to nullable, then re-added — MySQL won't let ->change()
 * touch a column that still has a foreign key referencing it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['faculty_id']);
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->unsignedInteger('faculty_id')->nullable()->change();
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('faculty_id')->references('id')->on('faculties')->cascadeOnDelete();
        });

        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['department_id']);
        });
        Schema::table('programs', function (Blueprint $table) {
            $table->unsignedInteger('department_id')->nullable()->change();
        });
        Schema::table('programs', function (Blueprint $table) {
            $table->foreign('department_id')->references('id')->on('departments')->cascadeOnDelete();

            $table->enum('program_category', ['DEGREE', 'POSTGRADUATE', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL'])
                ->default('DEGREE')
                ->after('department_id');
            $table->unsignedInteger('parent_academic_unit_id')->nullable()->after('program_category');
            $table->unsignedInteger('grading_scheme_id')->nullable()->after('min_credit_units');

            $table->foreign('parent_academic_unit_id')->references('id')->on('academic_units')->nullOnDelete();
            $table->foreign('grading_scheme_id')->references('id')->on('grading_schemes')->nullOnDelete();
            $table->index('program_category');
            $table->index('parent_academic_unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['parent_academic_unit_id']);
            $table->dropForeign(['grading_scheme_id']);
            $table->dropColumn(['program_category', 'parent_academic_unit_id', 'grading_scheme_id']);
        });

        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['department_id']);
        });
        Schema::table('programs', function (Blueprint $table) {
            $table->unsignedInteger('department_id')->nullable(false)->change();
        });
        Schema::table('programs', function (Blueprint $table) {
            $table->foreign('department_id')->references('id')->on('departments')->cascadeOnDelete();
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['faculty_id']);
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->unsignedInteger('faculty_id')->nullable(false)->change();
        });
        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('faculty_id')->references('id')->on('faculties')->cascadeOnDelete();
        });
    }
};
