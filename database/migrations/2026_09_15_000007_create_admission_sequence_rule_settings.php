<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A24, "Dynamic, Major-Program-Scoped Sequence Rules" (approved by product
 * 2026-09-15), SCHEMA_CHANGES.md §1. Lets an admin toggle each of the 6
 * fixed Precedence rules (COMPLETE_MUST_BE_LAST, FORM_AFTER_PROGRAM_CHOICE,
 * PROGRAM_CHOICE_AFTER_MAJOR_PROGRAM_CHOICE,
 * MAJOR_PROGRAM_CHOICE_MUST_BE_FIRST, ACCEPTANCE_PAYMENT_AFTER_DECISION,
 * TUITION_PAYMENT_AFTER_DECISION) on/off per major program — the 3
 * Integrity rules (duplicate-type / missing-type / missing-complete
 * checks) stay permanently enforced everywhere, never represented here.
 *
 * major_program_id null = the institution-default row (the fallback a
 * major program without its own override resolves to — deliberately the
 * OPPOSITE inheritance direction from A23's step-content model, per
 * README.md §5, confirmed by product). Purely additive: an empty table
 * reproduces today's exact hardcoded-always-on behavior for every scope
 * via the resolution order (own row -> institution-default row ->
 * hardcoded true) — no backfill, no migration risk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_sequence_rule_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->nullable();
            $table->string('rule_code', 64);
            $table->boolean('enabled');
            $table->unsignedInteger('updated_by_user_id');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('updated_by_user_id')->references('id')->on('users');
            $table->unique(['major_program_id', 'rule_code'], 'admission_seq_rule_settings_mp_rule_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_sequence_rule_settings');
    }
};
