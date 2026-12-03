<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A23, Dynamic Admission SCHEMA_CHANGES.md §2c (2026-09-15) — real gap
 * found while building the A23 backfill. `admission_form_fields.system_key`
 * was unique GLOBALLY (both this DB index and
 * CreateAdmissionFormFieldRequest's DUPLICATE_SYSTEM_FIELD check), but a
 * major-program-scoped copy of e.g. PERSONAL_INFO needs its own `dob`
 * field bound to the same systemKey as the institution-default step's —
 * resolveEffective() never shows both versions of a step in the same
 * resolved form at once (the more specific one always REPLACES the
 * default, never merges alongside it), so reusing a systemKey across
 * mutually-exclusive scopes can never produce a form asking the same
 * bound question twice. The Request-level check is now scoped to the
 * target step's own (programCategory, programId, majorProgramId) triple
 * instead — this migration drops the DB-level backstop that can't express
 * that scoping (it would need a JOIN to admission_step_definitions,
 * which a plain column index can't do), same "app-level check is the real
 * enforcement" pattern already used for every other scoped-uniqueness
 * case in this codebase (admission_step_definitions.step_key itself,
 * FeeType, etc.).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_form_fields', function (Blueprint $table) {
            $table->dropUnique('admission_form_fields_system_key_unique');
            $table->index('system_key');
        });
    }

    public function down(): void
    {
        Schema::table('admission_form_fields', function (Blueprint $table) {
            $table->dropIndex(['system_key']);
            $table->unique('system_key');
        });
    }
};
