<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Choice Program" admission step (sandbox/admission/admission_features_workflow.md) —
 * lets an applicant record their program/entry-mode/study-mode choice before an
 * AdmissionApplication exists, since that choice can affect fees and shouldn't be
 * buried inside the multi-step form the applicant only reaches after paying.
 * Unique per (user, session) so a returning applicant across sessions can choose
 * again, and updateOrCreate() lets them change their mind before paying.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_program_choices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('session_id');
            $table->unsignedInteger('program_id');
            $table->enum('entry_mode', ['UTME', 'DIRECT_ENTRY', 'TRANSFER']);
            $table->string('study_mode', 10)->default('online');
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('session_id')->references('id')->on('academic_sessions');
            $table->foreign('program_id')->references('id')->on('programs');
            $table->unique(['user_id', 'session_id']);
            $table->index('program_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_program_choices');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
