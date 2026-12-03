<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C5: grading_schemes.major_program_id (NULL = institution template,
 * editable by SUPER_ADMIN only) and one result_policies row per major
 * program.
 *
 * Seed choices (approved 2026-09-24, audit R2/Q6/Q8):
 *  - fee_gate_enabled = true, because publishing already withholds on
 *    outstanding fees today and switching it off silently would change
 *    live behaviour. Admins can turn it off per major program.
 *  - default_grading_scheme_id = the seeded "University 5-Point GPA"
 *    scheme (id resolved by name) so every program keeps resolving to
 *    exactly the scale it uses today (its rows are the historical
 *    grading_scheme_id = NULL scales; GradingEngineService normalises).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grading_schemes', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('is_active');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
        });

        Schema::create('result_policies', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->unique();
            $table->unsignedInteger('default_grading_scheme_id')->nullable();
            $table->boolean('fee_gate_enabled')->default(false);
            $table->decimal('adjustment_approval_threshold', 5, 2)->nullable();
            $table->enum('total_rounding', ['NONE', 'HALF_UP_INTEGER'])->default('NONE');
            $table->boolean('auto_pull_enabled')->default(false);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('default_grading_scheme_id')->references('id')->on('grading_schemes')->nullOnDelete();
        });

        $defaultSchemeId = DB::table('grading_schemes')->where('name', 'University 5-Point GPA')->value('id');

        foreach (DB::table('major_programs')->pluck('id') as $majorProgramId) {
            DB::table('result_policies')->insertOrIgnore([
                'major_program_id' => $majorProgramId,
                'default_grading_scheme_id' => $defaultSchemeId,
                'fee_gate_enabled' => true,
                'total_rounding' => 'NONE',
                'auto_pull_enabled' => false,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('result_policies');

        Schema::table('grading_schemes', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
