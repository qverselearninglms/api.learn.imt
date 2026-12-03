<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The readmission register (2026-12-03): every time a suspended, rusticated,
 * withdrawn or deferred student is brought back, with the approval that
 * allowed it, the session they resume in and the level they continue from.
 * What it changed is kept so a mistaken entry can be reversed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_readmissions')) {
            return;
        }

        Schema::create('student_readmissions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            // READMISSION (withdrawn), REINSTATEMENT (suspended, rusticated), RESUMPTION (deferred).
            $table->string('kind', 20);
            $table->string('from_status', 20);
            $table->unsignedInteger('resume_session_id');
            $table->unsignedInteger('resume_level_id')->nullable();
            $table->unsignedInteger('previous_level_id')->nullable();
            // SENATE, ACADEMIC_BOARD, VICE_CHANCELLOR, REGISTRAR, DEAN, OTHER.
            $table->string('approval_authority', 30);
            $table->string('approval_reference', 100);
            $table->date('approval_date');
            $table->text('reason');
            $table->text('conditions')->nullable();
            $table->unsignedInteger('standing_id')->nullable();
            $table->boolean('standing_created')->default(false);
            $table->json('previous_standing')->nullable();
            $table->boolean('reactivated_login')->default(false);
            $table->unsignedInteger('processed_by');
            $table->dateTime('reversed_at')->nullable();
            $table->unsignedInteger('reversed_by')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('resume_session_id')->references('id')->on('academic_sessions');
            $table->index('student_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_readmissions');
    }
};
