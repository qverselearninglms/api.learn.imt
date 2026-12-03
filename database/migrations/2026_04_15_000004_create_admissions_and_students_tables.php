<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_applications', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('application_number', 30)->unique();
            $table->unsignedInteger('session_id');
            $table->unsignedInteger('program_id');
            $table->enum('entry_mode', ['UTME', 'DIRECT_ENTRY', 'TRANSFER']);
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('email', 255);
            $table->string('phone_number', 20);
            $table->dateTime('date_of_birth');
            $table->enum('gender', ['MALE', 'FEMALE']);
            $table->string('nationality', 60)->default('Nigerian');
            $table->string('state_of_origin', 50);
            $table->string('lga_of_origin', 100);
            $table->string('religion', 30);
            $table->string('hometown', 100);
            $table->text('hometown_address');
            $table->text('contact_address');
            $table->boolean('has_disability')->default(false);
            $table->string('disability', 200)->nullable();
            $table->boolean('has_sponsor')->default(false);
            $table->string('sponsor_name', 200)->nullable();
            $table->string('sponsor_relationship', 30)->nullable();
            $table->string('sponsor_email', 255)->nullable();
            $table->text('sponsor_contact_address')->nullable();
            $table->string('sponsor_phone_number', 20)->nullable();
            $table->string('next_of_kin_name', 200);
            $table->string('next_of_kin_relationship', 30);
            $table->string('next_of_kin_phone_number', 20);
            $table->text('next_of_kin_address');
            $table->string('next_of_kin_email', 255)->nullable();
            $table->boolean('is_next_of_kin_primary_contact')->default(false);
            $table->string('next_of_kin_alt_phone', 20)->nullable();
            $table->string('next_of_kin_occupation', 100)->nullable();
            $table->string('next_of_kin_workplace', 100)->nullable();
            $table->boolean('awaiting_result')->default(false);
            $table->string('combined_result', 20)->nullable();
            $table->string('first_sitting_type', 10)->nullable();
            $table->string('first_sitting_year', 4)->nullable();
            $table->string('first_sitting_exam_number', 30)->nullable();
            $table->string('second_sitting_type', 10)->nullable();
            $table->string('second_sitting_year', 4)->nullable();
            $table->string('second_sitting_exam_number', 30)->nullable();
            $table->string('start_term', 30);
            $table->string('study_mode', 10)->default('online');
            $table->boolean('agreed_to_terms')->default(false);
            $table->string('previous_school', 200)->nullable();
            $table->string('previous_qualification', 100)->nullable();
            $table->string('jamb_reg_number', 15)->nullable();
            $table->integer('jamb_score')->nullable();
            $table->text('qualifications')->nullable();
            $table->enum('status', ['SUBMITTED', 'UNDER_REVIEW', 'ADMITTED', 'REJECTED'])->default('SUBMITTED');
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_comments')->nullable();
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('session_id')->references('id')->on('academic_sessions');
            $table->index('user_id');
            $table->index('session_id');
            $table->index('program_id');
            $table->index('email');
            $table->index('status');
        });

        Schema::create('application_documents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('application_id');
            $table->string('document_type', 30);
            $table->string('file_name', 255);
            $table->string('file_path');
            $table->integer('file_size');
            $table->string('mime_type', 100);
            $table->dateTime('uploaded_at')->useCurrent();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('application_id')->references('id')->on('admission_applications')->cascadeOnDelete();
            $table->index('application_id');
        });

        Schema::create('admissions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('application_id')->unique();
            $table->string('matric_number', 30)->unique();
            $table->string('admission_number', 30)->unique();
            $table->unsignedInteger('program_id');
            $table->unsignedInteger('level_id');
            $table->unsignedInteger('session_id');
            $table->dateTime('admission_date');
            $table->string('admission_type', 20);
            $table->enum('status', ['OFFERED', 'ACCEPTED', 'DECLINED', 'EXPIRED'])->default('OFFERED');
            $table->dateTime('expiry_date')->nullable();
            $table->unsignedInteger('created_by');
            $this->auditColumns($table);

            $table->foreign('application_id')->references('id')->on('admission_applications')->cascadeOnDelete();
            $table->foreign('program_id')->references('id')->on('programs');
            $table->foreign('level_id')->references('id')->on('levels');
            $table->foreign('session_id')->references('id')->on('academic_sessions');
            $table->index('program_id');
            $table->index('level_id');
            $table->index('session_id');
            $table->index('created_by');
        });

        Schema::create('students', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->unique();
            $table->unsignedInteger('admission_id')->nullable()->unique();
            $table->string('matric_number', 30)->unique();
            $table->unsignedInteger('program_id');
            $table->unsignedInteger('current_level_id');
            $table->enum('entry_mode', ['UTME', 'DIRECT_ENTRY', 'TRANSFER']);
            $table->enum('mode_of_study', ['FULL_TIME', 'PART_TIME', 'SANDWICH', 'DISTANCE']);
            $table->dateTime('admission_date');
            $table->dateTime('graduation_date')->nullable();
            $table->enum('status', ['ACTIVE', 'GRADUATED', 'WITHDRAWN', 'SUSPENDED', 'RUSTICATED', 'DEFERRED'])->default('ACTIVE');
            $table->decimal('current_cgpa', 3, 2)->nullable();
            $table->dateTime('date_of_birth');
            $table->enum('gender', ['MALE', 'FEMALE']);
            $table->string('nationality', 60)->default('Nigerian');
            $table->string('state_of_origin', 50);
            $table->string('lga_of_origin', 100);
            $table->string('religion', 30)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->string('genotype', 5)->nullable();
            $table->string('marital_status', 20)->nullable();
            $table->text('permanent_address');
            $table->text('contact_address');
            $table->string('guardian_name', 200);
            $table->string('guardian_phone', 20);
            $table->string('guardian_email', 255)->nullable();
            $table->text('guardian_address');
            $table->string('passport_photo')->nullable();
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('admission_id')->references('id')->on('admissions')->nullOnDelete();
            $table->foreign('program_id')->references('id')->on('programs');
            $table->foreign('current_level_id')->references('id')->on('levels');
            $table->index('program_id');
            $table->index('current_level_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
        Schema::dropIfExists('admissions');
        Schema::dropIfExists('application_documents');
        Schema::dropIfExists('admission_applications');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
