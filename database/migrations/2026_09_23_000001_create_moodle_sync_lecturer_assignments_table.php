<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Direct request, 2026-09-23: "Each time we create a tutor on the
 * portal, the tutor should also be created on moodle and they can be
 * able to move to moodle and see the courses they have created and
 * also create courses. The role they would have on moodle is the role
 * of a teacher."
 *
 * Confirmed by reading MoodleSyncService: pushUser() already resolves a
 * lecturer's role to 'editingteacher' (Moodle's own "Teacher" role — the
 * one that can edit course content; 'teacher' is "Non-editing teacher",
 * which cannot) and creates the bare Moodle account, but nothing ever
 * enrolled that lecturer into their assigned course's real Moodle course
 * as that role — only pushEnrollment() (student-only, hardcoded
 * roleid=5/Student) and the sync bot's own enrolment
 * (ensureSyncBotEnrolled()) exist. This table is the lecturer-side twin
 * of moodle_sync_enrollments, one row per CourseOfferingLecturer
 * assignment — can't reuse that table directly, its enrollment_id column
 * is a hard FK to student_enrollments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moodle_sync_lecturer_assignments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('offering_lecturer_id')->unique();
            $table->unsignedInteger('moodle_sync_user_id');
            $table->unsignedInteger('moodle_sync_course_id');
            $table->unsignedInteger('moodle_enrollment_id')->nullable();
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
            $table->enum('sync_direction', ['PUSH', 'PULL', 'BIDIRECTIONAL']);
            $table->dateTime('last_sync_at')->nullable();
            $table->text('sync_error')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('offering_lecturer_id')->references('id')->on('course_offering_lecturers')->cascadeOnDelete();
            $table->foreign('moodle_sync_user_id')->references('id')->on('moodle_sync_users')->cascadeOnDelete();
            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->index('moodle_sync_user_id');
            $table->index('moodle_sync_course_id');
            $table->index('sync_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_sync_lecturer_assignments');
    }
};
