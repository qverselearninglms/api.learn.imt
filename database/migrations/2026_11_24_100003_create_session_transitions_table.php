<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two-phase progression (2026-11-24): one row per phase-1 move from a source session to its next session. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_transitions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->nullable();
            $table->unsignedInteger('source_session_id');
            $table->unsignedInteger('target_session_id');
            $table->unsignedInteger('provisional_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('created_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->foreign('source_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->foreign('target_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['source_session_id', 'target_session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_transitions');
    }
};
