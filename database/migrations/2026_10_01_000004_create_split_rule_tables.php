<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payment routing (proposal, 2026-09-29) §4 — split rules, mirroring Credo's splitConfiguration shape (percentage/flat entries, one default). */
return new class extends Migration
{
    public function up(): void
    {
        // Defensive against a partial prior failure — see
        // 2026_10_01_000002's own comment for the full story.
        Schema::dropIfExists('split_rule_entries');
        Schema::dropIfExists('split_rules');

        // Confirmed live 2026-10-03 — see 2026_10_01_000002's comment:
        // this environment's MySQL can't combine a STORED generated
        // column with a foreign key on the same table at all. The
        // originally-designed "one active rule per (majorProgramId,
        // feeTypeId)" constraint via a generated active_key column isn't
        // portable here — dropped; already enforced in
        // SplitRuleService::upsert() regardless (it was always checked
        // there too, as the real 409 SPLIT_RULE_EXISTS source — the DB
        // constraint was pure defense-in-depth, not load-bearing).
        Schema::create('split_rules', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id');
            $table->unsignedInteger('fee_type_id')->nullable(); // NULL = every fee of the program
            $table->enum('fee_bearer', ['CUSTOMER', 'INSTITUTION'])->default('INSTITUTION');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('updated_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('fee_type_id')->references('id')->on('fee_types')->cascadeOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['major_program_id', 'fee_type_id', 'is_active']);
        });

        Schema::create('split_rule_entries', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('split_rule_id');
            $table->unsignedInteger('settlement_account_id');
            $table->enum('split_type', ['PERCENTAGE', 'FLAT']);
            $table->decimal('value', 14, 2); // 0 on the default entry
            $table->boolean('is_default')->default(false);
            $table->smallInteger('sort_order')->unsigned()->default(0);

            $table->foreign('split_rule_id')->references('id')->on('split_rules')->cascadeOnDelete();
            // RESTRICT (Laravel's default on a plain foreign()) — backs ACCOUNT_IN_SPLIT_RULE.
            $table->foreign('settlement_account_id')->references('id')->on('settlement_accounts');
            $table->unique(['split_rule_id', 'settlement_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('split_rule_entries');
        Schema::dropIfExists('split_rules');
    }
};
