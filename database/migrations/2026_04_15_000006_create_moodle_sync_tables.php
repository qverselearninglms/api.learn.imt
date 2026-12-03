<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moodle_sync_categories', function (Blueprint $table) {
            $table->increments('id');
            $table->string('entity_type', 30);
            $table->unsignedInteger('entity_id');
            $table->unsignedInteger('moodle_category_id')->unique();
            $table->string('moodle_category_name', 255);
            $table->unsignedInteger('parent_moodle_category_id')->nullable();
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
            $table->enum('sync_direction', ['PUSH', 'PULL', 'BIDIRECTIONAL']);
            $table->dateTime('last_sync_at')->nullable();
            $table->text('sync_error')->nullable();
            $this->auditColumns($table);

            $table->unique(['entity_type', 'entity_id']);
            $table->index('sync_status');
        });

        Schema::create('moodle_sync_users', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->unique();
            $table->unsignedInteger('moodle_user_id')->unique();
            $table->string('moodle_username', 100);
            $table->string('moodle_role', 30);
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
            $table->enum('sync_direction', ['PUSH', 'PULL', 'BIDIRECTIONAL']);
            $table->dateTime('last_sync_at')->nullable();
            $table->text('sync_error')->nullable();
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index('sync_status');
            $table->index('moodle_role');
        });

        Schema::create('moodle_sync_courses', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_offering_id')->unique();
            $table->unsignedInteger('moodle_course_id')->unique();
            $table->unsignedInteger('moodle_category_id')->nullable();
            $table->string('moodle_short_name', 100);
            $table->string('moodle_full_name', 255);
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
            $table->enum('sync_direction', ['PUSH', 'PULL', 'BIDIRECTIONAL']);
            $table->dateTime('last_sync_at')->nullable();
            $table->text('sync_error')->nullable();
            $this->auditColumns($table);

            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->index('sync_status');
        });

        Schema::create('moodle_sync_enrollments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('enrollment_id')->unique();
            $table->unsignedInteger('moodle_sync_user_id');
            $table->unsignedInteger('moodle_sync_course_id');
            $table->unsignedInteger('moodle_enrollment_id')->nullable();
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
            $table->enum('sync_direction', ['PUSH', 'PULL', 'BIDIRECTIONAL']);
            $table->dateTime('last_sync_at')->nullable();
            $table->text('sync_error')->nullable();
            $this->auditColumns($table);

            $table->foreign('enrollment_id')->references('id')->on('student_enrollments')->cascadeOnDelete();
            $table->foreign('moodle_sync_user_id')->references('id')->on('moodle_sync_users')->cascadeOnDelete();
            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->index('moodle_sync_user_id');
            $table->index('moodle_sync_course_id');
            $table->index('sync_status');
        });

        Schema::create('moodle_sync_assessments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('moodle_sync_course_id');
            $table->unsignedInteger('moodle_assessment_id')->unique();
            $table->string('assessment_type', 30);
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->dateTime('due_date')->nullable();
            $table->decimal('max_grade', 8, 2)->nullable();
            $table->boolean('is_visible')->default(true);
            $table->dateTime('last_sync_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->index('moodle_sync_course_id');
            $table->index('assessment_type');
            $table->index('due_date');
        });

        Schema::create('moodle_sync_grades', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('moodle_sync_course_id');
            $table->unsignedInteger('moodle_sync_user_id');
            $table->unsignedInteger('moodle_grade_item_id');
            $table->string('item_name', 255);
            $table->decimal('grade', 8, 2)->nullable();
            $table->decimal('max_grade', 8, 2)->nullable();
            $table->text('feedback')->nullable();
            $table->dateTime('graded_at')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->foreign('moodle_sync_user_id')->references('id')->on('moodle_sync_users')->cascadeOnDelete();
            $table->unique(['moodle_sync_course_id', 'moodle_sync_user_id', 'moodle_grade_item_id'], 'msg_course_user_item_unique');
            $table->index('moodle_sync_course_id');
            $table->index('moodle_sync_user_id');
        });

        Schema::create('moodle_sync_calendar_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('moodle_sync_course_id')->nullable();
            $table->unsignedInteger('moodle_event_id')->unique();
            $table->string('event_type', 30);
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->dateTime('start_date');
            $table->dateTime('end_date')->nullable();
            $table->string('meeting_url', 500)->nullable();
            $table->boolean('is_visible')->default(true);
            $table->dateTime('last_sync_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('moodle_sync_course_id')->references('id')->on('moodle_sync_courses')->cascadeOnDelete();
            $table->index('moodle_sync_course_id');
            $table->index('event_type');
            $table->index('start_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_sync_calendar_events');
        Schema::dropIfExists('moodle_sync_grades');
        Schema::dropIfExists('moodle_sync_assessments');
        Schema::dropIfExists('moodle_sync_enrollments');
        Schema::dropIfExists('moodle_sync_courses');
        Schema::dropIfExists('moodle_sync_users');
        Schema::dropIfExists('moodle_sync_categories');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
