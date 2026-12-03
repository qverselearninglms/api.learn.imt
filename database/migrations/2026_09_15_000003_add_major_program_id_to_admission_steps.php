<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A22, Dynamic Admission API_CONTRACTS.md §2.5 (2026-09-15) —
 * AdmissionStepDefinition.majorProgramId. A third, orthogonal scope
 * axis alongside programCategory/programId: the same step `key` (e.g.
 * a "customise"-copied COMPLETE stage) must be creatable once per major
 * program, exactly like it already can once per programCategory/
 * programId. The unique index backing key uniqueness widens to include
 * it — without that, a major-program-scoped create of an already-used
 * key would be rejected as a duplicate against the institution-default
 * row, defeating the feature entirely (this was confirmed live as the
 * exact 422 the frontend hit before this column existed at all).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('program_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->index('major_program_id');
        });

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropUnique('admission_step_defs_group_key_scope_unique');
        });
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->unique(
                ['group', 'step_key', 'program_category', 'program_id', 'major_program_id'],
                'admission_step_defs_group_key_scope_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropUnique('admission_step_defs_group_key_scope_unique');
        });
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->unique(
                ['group', 'step_key', 'program_category', 'program_id'],
                'admission_step_defs_group_key_scope_unique'
            );
        });

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
