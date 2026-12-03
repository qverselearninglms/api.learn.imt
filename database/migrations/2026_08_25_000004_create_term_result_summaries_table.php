<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §5. The non-credit-weighted
 * equivalent of cgpa_history — a WAEC-style term average + class position,
 * for students on a SIMPLE_AVERAGE GradingScheme. Only created_at (no
 * updated_at), matching the existing cgpa_history table's convention: a
 * row is a point-in-time snapshot written once at publish time, never
 * edited in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('term_result_summaries', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('semester_id');
            $table->decimal('average_score', 5, 2);
            $table->integer('subject_count');
            $table->integer('position_in_class')->nullable();
            $table->integer('total_students_in_class')->nullable();
            $table->decimal('cumulative_average', 5, 2)->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('semester_id')->references('id')->on('semesters');
            $table->unique(['student_id', 'semester_id']);
            $table->index('student_id');
            $table->index('semester_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('term_result_summaries');
    }
};
