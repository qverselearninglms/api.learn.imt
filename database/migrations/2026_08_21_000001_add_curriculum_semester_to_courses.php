<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * course_module_missing_curriculum_semester_field.md — `curriculumSemester`
 * (1 = First Semester of the course's level, 2 = Second, null = not yet
 * assigned) is a property of the course's place in the curriculum, distinct
 * from CourseOffering.semesterId (when a specific session's class actually
 * runs). A course belongs to exactly one level already, so a scalar term
 * number on the same row is sufficient — no new table, no FK.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('courses', 'curriculum_semester')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->unsignedTinyInteger('curriculum_semester')->nullable()->after('level_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('courses', 'curriculum_semester')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('curriculum_semester');
            });
        }
    }
};
