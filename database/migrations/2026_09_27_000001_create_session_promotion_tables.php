<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Session promotion, session standing and carryovers (A47).
 * sandbox/session-promotion/SCHEMA_CHANGES.md. Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('semesters', function (Blueprint $table) {
            $table->dateTime('locked_at')->nullable()->after('registration_end');
            $table->unsignedInteger('locked_by')->nullable()->after('locked_at');
            $table->foreign('locked_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dateTime('locked_at')->nullable()->after('is_active');
            $table->unsignedInteger('locked_by')->nullable()->after('locked_at');
            $table->foreign('locked_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('waived_by')->nullable()->after('status');
            $table->dateTime('waived_at')->nullable()->after('waived_by');
            $table->text('waiver_reason')->nullable()->after('waived_at');
            $table->foreign('waived_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('promotion_policies', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->unique();
            $table->decimal('probation_cgpa_below', 3, 2)->default(1.50);
            $table->decimal('withdraw_cgpa_below', 3, 2)->default(1.00);
            $table->enum('probation_mode', ['PROMOTE_ON_PROBATION', 'REPEAT_LEVEL'])->default('PROMOTE_ON_PROBATION');
            $table->unsignedInteger('max_outstanding_units_before_repeat')->nullable();
            $table->unsignedTinyInteger('max_extra_sessions')->default(2);
            $table->enum('retake_policy', ['COUNT_ALL_ATTEMPTS', 'REPLACE_WITH_LATEST', 'KEEP_BEST'])->default('COUNT_ALL_ATTEMPTS');
            $table->enum('elective_failure_mode', ['RETAKE_SAME', 'ANY_ELECTIVE_SAME_UNITS'])->default('RETAKE_SAME');
            $table->unsignedInteger('max_credit_units_per_semester')->default(24);
            $table->unsignedInteger('min_credit_units_per_semester')->default(15);
            $table->boolean('block_registration_on_prior_debt')->default(true);
            $table->boolean('require_published_results_before_next_semester')->default(false);
            $table->unsignedInteger('carryover_fee_type_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('carryover_fee_type_id')->references('id')->on('fee_types')->nullOnDelete();
        });

        Schema::create('student_session_standings', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('academic_session_id');
            $table->unsignedInteger('program_id');
            $table->unsignedInteger('level_id');
            $table->unsignedInteger('next_level_id')->nullable();
            $table->enum('registration_status', ['NOT_REGISTERED', 'REGISTERED', 'DEFERRED'])->default('NOT_REGISTERED');
            $table->string('system_outcome', 30)->nullable();
            $table->string('outcome', 30)->default('PENDING');
            $table->text('override_reason')->nullable();
            $table->unsignedInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->decimal('gpa', 3, 2)->nullable();
            $table->decimal('cgpa', 3, 2)->nullable();
            $table->unsignedInteger('credit_units_earned')->nullable();
            $table->unsignedInteger('outstanding_carryover_units')->default(0);
            $table->string('financial_status', 20)->nullable();
            $table->decimal('outstanding_amount', 12, 2)->nullable();
            $table->unsignedInteger('debt_override_by')->nullable();
            $table->dateTime('debt_override_at')->nullable();
            $table->text('debt_override_reason')->nullable();
            $table->unsignedInteger('promotion_run_id')->nullable();
            $table->enum('state', ['OPEN', 'FINALIZED', 'VOIDED'])->default('OPEN');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('academic_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->foreign('program_id')->references('id')->on('programs');
            $table->foreign('level_id')->references('id')->on('levels');
            $table->foreign('next_level_id')->references('id')->on('levels')->nullOnDelete();
            $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('debt_override_by')->references('id')->on('users')->nullOnDelete();

            $table->unique(['student_id', 'academic_session_id']);
            $table->index('academic_session_id');
            $table->index('level_id');
            $table->index('outcome');
            $table->index('state');
            $table->index('promotion_run_id');
        });

        Schema::create('promotion_runs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id');
            $table->unsignedInteger('source_session_id');
            $table->unsignedInteger('target_session_id');
            $table->enum('status', ['QUEUED', 'PREVIEWING', 'PREVIEW_READY', 'COMMITTING', 'COMMITTED', 'FAILED', 'REVERSED', 'DISCARDED'])->default('QUEUED');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->json('counts')->nullable();
            $table->unsignedInteger('exception_count')->default(0);
            $table->unsignedInteger('override_count')->default(0);
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('committed_by')->nullable();
            $table->dateTime('committed_at')->nullable();
            $table->unsignedInteger('reversed_by')->nullable();
            $table->dateTime('reversed_at')->nullable();
            $table->text('reverse_reason')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('source_session_id')->references('id')->on('academic_sessions');
            $table->foreign('target_session_id')->references('id')->on('academic_sessions');
            $table->foreign('created_by')->references('id')->on('users');
            $table->foreign('committed_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reversed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['major_program_id', 'status']);
        });

        Schema::create('promotion_run_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('promotion_run_id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('source_standing_id')->nullable();
            $table->unsignedInteger('program_id');
            $table->unsignedInteger('current_level_id');
            $table->unsignedInteger('proposed_next_level_id')->nullable();
            $table->unsignedInteger('final_next_level_id')->nullable();
            $table->string('system_outcome', 30);
            $table->string('final_outcome', 30);
            $table->text('override_reason')->nullable();
            $table->unsignedInteger('overridden_by')->nullable();
            $table->dateTime('overridden_at')->nullable();
            $table->decimal('gpa', 3, 2)->nullable();
            $table->decimal('cgpa', 3, 2)->nullable();
            $table->unsignedInteger('credit_units_earned')->nullable();
            $table->unsignedInteger('outstanding_carryover_units')->default(0);
            $table->string('financial_status', 20)->nullable();
            $table->decimal('outstanding_amount', 12, 2)->nullable();
            $table->json('exception_codes')->nullable();
            $table->dateTime('committed_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('promotion_run_id')->references('id')->on('promotion_runs')->cascadeOnDelete();
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('source_standing_id')->references('id')->on('student_session_standings')->nullOnDelete();
            $table->foreign('program_id')->references('id')->on('programs');
            $table->foreign('current_level_id')->references('id')->on('levels');
            $table->foreign('proposed_next_level_id')->references('id')->on('levels')->nullOnDelete();
            $table->foreign('final_next_level_id')->references('id')->on('levels')->nullOnDelete();
            $table->foreign('overridden_by')->references('id')->on('users')->nullOnDelete();

            $table->unique(['promotion_run_id', 'student_id']);
            $table->index(['promotion_run_id', 'final_outcome']);
        });

        // Deferred FK now that promotion_runs exists.
        Schema::table('student_session_standings', function (Blueprint $table) {
            $table->foreign('promotion_run_id')->references('id')->on('promotion_runs')->nullOnDelete();
        });

        $defaultMajorProgramId = DB::table('major_programs')->orderBy('id')->value('id');
        foreach (DB::table('major_programs')->pluck('id') as $majorProgramId) {
            DB::table('promotion_policies')->insertOrIgnore([
                'major_program_id' => $majorProgramId,
                'probation_cgpa_below' => 1.50,
                'withdraw_cgpa_below' => 1.00,
                'probation_mode' => 'PROMOTE_ON_PROBATION',
                'max_extra_sessions' => 2,
                'retake_policy' => 'COUNT_ALL_ATTEMPTS',
                'elective_failure_mode' => 'RETAKE_SAME',
                'max_credit_units_per_semester' => 24,
                'min_credit_units_per_semester' => 15,
                'block_registration_on_prior_debt' => true,
                'require_published_results_before_next_semester' => false,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('student_session_standings', function (Blueprint $table) {
            $table->dropForeign(['promotion_run_id']);
        });
        Schema::dropIfExists('promotion_run_items');
        Schema::dropIfExists('promotion_runs');
        Schema::dropIfExists('student_session_standings');
        Schema::dropIfExists('promotion_policies');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['waived_by']);
            $table->dropColumn(['waived_by', 'waived_at', 'waiver_reason']);
        });
        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dropForeign(['locked_by']);
            $table->dropColumn(['locked_at', 'locked_by']);
        });
        Schema::table('semesters', function (Blueprint $table) {
            $table->dropForeign(['locked_by']);
            $table->dropColumn(['locked_at', 'locked_by']);
        });
    }
};
