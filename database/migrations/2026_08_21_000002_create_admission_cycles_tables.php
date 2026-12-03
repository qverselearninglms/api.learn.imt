<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * admission_module_missing_admission_cycle_feature.md — real backing for
 * "open and close admissions per academic session," replacing the
 * frontend's in-memory dummyAdmissionCycleApi/dummyAdmissionRequirementApi
 * mock. A session can have more than one cycle (e.g. UG + PG in the same
 * session), so no uniqueness constraint on sessionId alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_cycles', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('session_id');
            $table->enum('status', ['DRAFT', 'OPEN', 'CLOSED'])->default('DRAFT');
            $table->dateTime('application_start_date');
            $table->dateTime('application_end_date')->nullable();
            $table->boolean('late_application_allowed')->default(false);
            $table->decimal('late_application_fee', 10, 2)->nullable();
            $table->integer('max_applications')->default(0); // 0 = unlimited
            $table->boolean('require_documents')->default(true);
            $table->json('required_documents')->nullable(); // string[]
            $table->string('notification_email', 255)->nullable();
            $table->text('instructions')->nullable();
            $this->auditColumns($table);

            $table->foreign('session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->index('session_id');
            $table->index('status');
        });

        Schema::create('admission_cycle_requirements', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('admission_cycle_id');
            $table->unsignedInteger('program_id')->nullable(); // null = applies to every program in the cycle
            $table->integer('min_age')->default(0); // 0 = no minimum
            $table->integer('max_age')->default(0); // 0 = no maximum
            $table->integer('min_credits')->default(5);
            $table->json('required_subjects')->nullable(); // string[]
            $table->text('description')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('admission_cycle_id')->references('id')->on('admission_cycles')->cascadeOnDelete();
            $table->foreign('program_id')->references('id')->on('programs');
            $table->index('admission_cycle_id');
            $table->index('program_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_cycle_requirements');
        Schema::dropIfExists('admission_cycles');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
