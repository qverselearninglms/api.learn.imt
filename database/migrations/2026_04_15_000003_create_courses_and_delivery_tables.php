<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 15)->unique();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->integer('credit_units');
            $table->enum('course_type', ['GENERAL', 'FACULTY', 'DEPARTMENTAL', 'ELECTIVE']);
            $table->unsignedInteger('level_id');
            $table->unsignedInteger('owning_department_id')->nullable();
            $table->longText('syllabus')->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('level_id')->references('id')->on('levels');
            $table->foreign('owning_department_id')->references('id')->on('departments');
            $table->index('level_id');
            $table->index('owning_department_id');
            $table->index('course_type');
        });

        Schema::create('program_courses', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('program_id');
            $table->unsignedInteger('course_id');
            $table->boolean('is_required')->default(true);
            $this->auditColumns($table);

            $table->foreign('program_id')->references('id')->on('programs')->cascadeOnDelete();
            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->unique(['program_id', 'course_id']);
            $table->index('program_id');
            $table->index('course_id');
        });

        Schema::create('course_offerings', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_id');
            $table->unsignedInteger('academic_session_id');
            $table->unsignedInteger('semester_id');
            $table->integer('max_capacity')->nullable();
            $table->enum('status', ['PLANNED', 'OPEN', 'CLOSED', 'CANCELLED'])->default('PLANNED');
            $this->auditColumns($table);

            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->foreign('academic_session_id')->references('id')->on('academic_sessions');
            $table->foreign('semester_id')->references('id')->on('semesters');
            $table->unique(['course_id', 'semester_id']);
            $table->index('course_id');
            $table->index('academic_session_id');
            $table->index('semester_id');
        });

        Schema::create('course_offering_lecturers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('offering_id');
            $table->unsignedInteger('lecturer_id');
            $table->string('role', 20)->default('primary');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('lecturer_id')->references('id')->on('lecturers')->cascadeOnDelete();
            $table->unique(['offering_id', 'lecturer_id']);
            $table->index('offering_id');
            $table->index('lecturer_id');
        });

        Schema::create('course_prerequisites', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_id');
            $table->unsignedInteger('prerequisite_id');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->foreign('prerequisite_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->unique(['course_id', 'prerequisite_id']);
            $table->index('course_id');
            $table->index('prerequisite_id');
        });

        Schema::create('class_schedules', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('offering_id');
            $table->unsignedInteger('lecturer_id');
            $table->string('day_of_week', 10);
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->string('venue', 100);
            $table->string('class_type', 20);
            $this->auditColumns($table);

            $table->foreign('offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('lecturer_id')->references('id')->on('lecturers')->cascadeOnDelete();
            $table->index('offering_id');
            $table->index('lecturer_id');
        });

        Schema::create('attendance', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('schedule_id');
            $table->dateTime('attendance_date');
            $table->string('status', 10);
            $table->text('remarks')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('schedule_id')->references('id')->on('class_schedules')->cascadeOnDelete();
            $table->unique(['student_id', 'schedule_id', 'attendance_date']);
            $table->index('student_id');
            $table->index('schedule_id');
        });

        Schema::create('grade_scales', function (Blueprint $table) {
            $table->increments('id');
            $table->string('grade', 2)->unique();
            $table->decimal('min_score', 5, 2);
            $table->decimal('max_score', 5, 2);
            $table->decimal('grade_point', 3, 2);
            $table->string('description', 50)->nullable();
            $this->auditColumns($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_scales');
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('class_schedules');
        Schema::dropIfExists('course_prerequisites');
        Schema::dropIfExists('course_offering_lecturers');
        Schema::dropIfExists('course_offerings');
        Schema::dropIfExists('program_courses');
        Schema::dropIfExists('courses');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
