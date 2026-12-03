<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faculties', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 200);
            $table->string('code', 10)->unique();
            $table->text('description')->nullable();
            $table->unsignedInteger('dean_user_id')->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone_number', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->index('dean_user_id');
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('faculty_id');
            $table->string('name', 200);
            $table->string('code', 10)->unique();
            $table->text('description')->nullable();
            $table->unsignedInteger('hod_user_id')->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone_number', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('faculty_id')->references('id')->on('faculties')->cascadeOnDelete();
            $table->index('faculty_id');
            $table->index('hod_user_id');
        });

        Schema::create('levels', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 20)->unique();
            $table->integer('numeric_value')->unique();
            $this->auditColumns($table);
        });

        Schema::create('academic_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 20)->unique();
            $table->dateTime('start_date');
            $table->dateTime('end_date');
            $table->boolean('is_active')->default(false);
            $this->auditColumns($table);
        });

        Schema::create('semesters', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('academic_session_id');
            $table->string('name', 30);
            $table->dateTime('start_date');
            $table->dateTime('end_date');
            $table->boolean('is_active')->default(false);
            $table->dateTime('registration_start')->nullable();
            $table->dateTime('registration_end')->nullable();
            $this->auditColumns($table);

            $table->foreign('academic_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->index('academic_session_id');
        });

        Schema::create('programs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('department_id');
            $table->string('name', 200);
            $table->string('code', 20)->unique();
            $table->string('degree_type', 30);
            $table->integer('duration_years');
            $table->text('description')->nullable();
            $table->text('admission_requirements')->nullable();
            $table->integer('min_credit_units');
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('department_id')->references('id')->on('departments')->cascadeOnDelete();
            $table->index('department_id');
        });

        Schema::create('lecturers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->unique();
            $table->string('staff_number', 30)->unique();
            $table->unsignedInteger('department_id');
            $table->string('designation', 100);
            $table->string('specialization', 200)->nullable();
            $table->string('office_location', 100)->nullable();
            $table->string('office_phone', 20)->nullable();
            $table->dateTime('date_of_birth')->nullable();
            $table->enum('gender', ['MALE', 'FEMALE'])->nullable();
            $table->string('nationality', 60)->nullable();
            $table->string('state_of_origin', 50)->nullable();
            $table->text('qualifications')->nullable();
            $table->text('research_areas')->nullable();
            $table->text('publications')->nullable();
            $table->text('bio')->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('department_id')->references('id')->on('departments');
            $table->index('department_id');
        });

        Schema::create('staff', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->unique();
            $table->string('staff_number', 30)->unique();
            $table->unsignedInteger('department_id')->nullable();
            $table->string('designation', 100);
            $table->string('job_title', 100);
            $table->string('office_location', 100)->nullable();
            $table->string('office_phone', 20)->nullable();
            $table->dateTime('date_of_birth')->nullable();
            $table->enum('gender', ['MALE', 'FEMALE'])->nullable();
            $table->string('nationality', 60)->nullable();
            $table->string('state_of_origin', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('department_id')->references('id')->on('departments')->nullOnDelete();
            $table->index('department_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff');
        Schema::dropIfExists('lecturers');
        Schema::dropIfExists('programs');
        Schema::dropIfExists('semesters');
        Schema::dropIfExists('academic_sessions');
        Schema::dropIfExists('levels');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('faculties');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
