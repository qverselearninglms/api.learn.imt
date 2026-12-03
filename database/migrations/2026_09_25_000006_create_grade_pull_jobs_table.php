<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** C5 — parent record for one Moodle grade pull (one queued job per offering underneath it). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_pull_jobs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('semester_id');
            $table->unsignedInteger('major_program_id')->nullable();
            $table->unsignedInteger('requested_by')->nullable();
            $table->enum('status', ['QUEUED', 'RUNNING', 'COMPLETED', 'FAILED', 'PARTIAL'])->default('QUEUED');
            $table->unsignedInteger('offerings_total')->default(0);
            $table->unsignedInteger('offerings_done')->default(0);
            $table->unsignedInteger('rows_created')->default(0);
            $table->unsignedInteger('rows_updated')->default(0);
            $table->json('error_summary')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('semester_id')->references('id')->on('semesters')->cascadeOnDelete();
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['semester_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_pull_jobs');
    }
};
