<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deferment of admission (2026-12-03): a newly admitted student asks to
 * start in a later academic year, with a reason; an admin approves or
 * rejects it. What an approval changed is kept on the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_deferments')) {
            return;
        }

        Schema::create('student_deferments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            // The session they were admitted into when they applied.
            $table->unsignedInteger('from_session_id')->nullable();
            // The academic year they want to start in, e.g. "2027/2028"; the
            // session itself may not have been created yet.
            $table->string('target_year', 9);
            $table->unsignedInteger('target_session_id')->nullable();
            // FINANCIAL, HEALTH, FAMILY, WORK, TRAVEL, OTHER.
            $table->string('reason_category', 20);
            $table->text('reason');
            // PENDING, APPROVED, REJECTED, CANCELLED.
            $table->string('status', 20)->default('PENDING');
            $table->unsignedInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->string('previous_status', 20)->nullable();
            $table->unsignedInteger('previous_entry_session_id')->nullable();
            $table->json('dropped_enrollment_ids')->nullable();
            $table->timestamps();

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->index(['student_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_deferments');
    }
};
