<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam clearance (tuition) + Moodle exam lock —
 * docs/two-phase-progression/SCHEMA_CHANGES.md ("exam_clearance_overrides",
 * "exam_clearance_lms_groups"). Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_clearance_overrides', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('semester_id');
            $table->text('reason');
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('deleted_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->dateTime('deleted_at')->nullable();
            // MySQL has no partial unique index: this generated column is 1
            // for the live row and NULL once soft-deleted (NULLs never clash),
            // so (student, semester, active_flag) allows exactly one live
            // override and any number of cleared ones.
            $table->unsignedTinyInteger('active_flag')->nullable()->storedAs('IF(`deleted_at` IS NULL, 1, NULL)');

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('semester_id')->references('id')->on('semesters')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('deleted_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['student_id', 'semester_id', 'active_flag'], 'exam_clearance_overrides_active_unique');
            $table->index('semester_id');
        });

        Schema::create('exam_clearance_lms_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_offering_id')->unique();
            $table->unsignedInteger('moodle_course_id')->nullable();
            $table->unsignedInteger('moodle_group_id')->nullable();
            $table->enum('status', ['PENDING', 'SYNCED', 'FAILED'])->default('PENDING');
            $table->unsignedInteger('member_count')->default(0);
            $table->text('error')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_clearance_lms_groups');
        Schema::dropIfExists('exam_clearance_overrides');
    }
};
