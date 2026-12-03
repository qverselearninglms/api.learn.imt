<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Results-from-Moodle contract C5. Additive only: existing consumers keep
 * reading ca_score / exam_score / total_score, which from now on mean
 * "effective" (raw + adjustments). raw_* hold the Moodle-derived values.
 * Every pre-existing row was typed in by a tutor, so it is backfilled
 * source = MANUAL and is never touched by a Moodle re-pull.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->enum('source', ['MOODLE', 'MANUAL'])->default('MOODLE')->after('semester_id');
            $table->decimal('raw_ca_score', 5, 2)->nullable()->after('source');
            $table->decimal('raw_exam_score', 5, 2)->nullable()->after('raw_ca_score');
            $table->decimal('adjustment_total', 6, 2)->default(0)->after('exam_score');
            $table->unsignedInteger('grading_scheme_id')->nullable()->after('grade_scale_id');
            $table->json('flags')->nullable()->after('remarks');
            $table->dateTime('moodle_pulled_at')->nullable()->after('flags');
            $table->unsignedInteger('submitted_by')->nullable()->after('moodle_pulled_at');
            $table->dateTime('submitted_at')->nullable()->after('submitted_by');
            $table->unsignedInteger('published_by')->nullable()->after('approved_at');
            $table->dateTime('published_at')->nullable()->after('published_by');

            $table->foreign('grading_scheme_id')->references('id')->on('grading_schemes')->nullOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('published_by')->references('id')->on('users')->nullOnDelete();
            $table->index('source');
        });

        DB::table('grades')->update(['source' => 'MANUAL']);
    }

    public function down(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->dropForeign(['grading_scheme_id']);
            $table->dropForeign(['submitted_by']);
            $table->dropForeign(['published_by']);
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'raw_ca_score', 'raw_exam_score', 'adjustment_total', 'grading_scheme_id', 'flags', 'moodle_pulled_at', 'submitted_by', 'submitted_at', 'published_by', 'published_at']);
        });
    }
};
