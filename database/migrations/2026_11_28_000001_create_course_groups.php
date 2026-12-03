<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Course groups (2026-11-28): courses that belong to every programme of a
 * major programme rather than to one department, such as General Studies
 * (GST) and Digital Orientation. Each group comes from a Moodle category;
 * its sub-categories say the level and semester ("GST 100 LEVEL" >
 * "GST 100 1ST SM"). A group is never a faculty or department, so it never
 * appears in admission choices.
 *
 * The group keeps its courses on every programme's curriculum
 * (program_courses rows carrying course_group_id), so registration,
 * enrolment, carryovers, results and offerings treat them like any other
 * compulsory course. New tables and nullable columns only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100);
            $table->string('code', 20)->unique();
            $table->unsignedInteger('moodle_category_id')->nullable()->unique();
            $table->unsignedInteger('major_program_id')->nullable();
            // Direct-entry students also take its courses below their entry level (GST: yes).
            $table->boolean('required_for_direct_entry')->default(false);
            $table->boolean('is_active')->default(true);
            $table->dateTime('last_synced_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
        });

        Schema::create('course_group_categories', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_group_id');
            $table->unsignedInteger('moodle_category_id')->unique();
            $table->unsignedInteger('parent_moodle_category_id')->nullable();
            $table->string('name', 255);
            $table->unsignedInteger('level_id')->nullable();
            $table->unsignedTinyInteger('term_number')->nullable();
            $table->timestamps();

            $table->foreign('course_group_id')->references('id')->on('course_groups')->cascadeOnDelete();
            $table->foreign('level_id')->references('id')->on('levels')->nullOnDelete();
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->unsignedInteger('course_group_id')->nullable()->after('course_type');
            $table->foreign('course_group_id')->references('id')->on('course_groups')->nullOnDelete();
        });

        Schema::table('program_courses', function (Blueprint $table) {
            // Set on rows a course group added; removed with the group.
            $table->unsignedInteger('course_group_id')->nullable()->after('is_required');
            $table->foreign('course_group_id')->references('id')->on('course_groups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('program_courses', function (Blueprint $table) {
            $table->dropForeign(['course_group_id']);
            $table->dropColumn('course_group_id');
        });
        Schema::table('courses', function (Blueprint $table) {
            $table->dropForeign(['course_group_id']);
            $table->dropColumn('course_group_id');
        });
        Schema::dropIfExists('course_group_categories');
        Schema::dropIfExists('course_groups');
    }
};
