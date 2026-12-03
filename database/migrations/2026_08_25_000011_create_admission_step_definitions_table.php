<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MISSING_BACKEND_APIS.md §2.2 "Admission Step Registry" — the spec doc it
 * points at (sandbox/admission/admission_features_workflow.md) doesn't
 * exist anywhere in this repo or in anything provided this session
 * (confirmed: not in QHUB-API-SANDBOX-SCHEMA-WORKFLOW/, not in
 * schema.prisma, which only has the 8 steps baked directly into
 * AdmissionApplication's own columns as fixed fields — see its "Step 1:
 * Personal Information" etc. comments). Built from scratch, in sync with
 * the one sibling feature that WAS already built without a canonical
 * schema.prisma entry either (admission_cycles, see that migration's own
 * docblock) — same flat-table-plus-service-plus-controller shape, admin-
 * write / any-authenticated-user-read.
 *
 * step_key is the stable identifier the frontend's known step components
 * map onto (matches admission_README.md's existing 8-step table exactly,
 * seeded as day-one data in the next migration) — an admin can reorder,
 * rename the display label, toggle required/active, or add an
 * institution-specific step, but the actual field list per step stays
 * frontend-defined per key. A full server-defined form-builder (per-field
 * JSON schema) was deliberately not built — no spec asked for one, and
 * the fixed AdmissionApplication columns this step maps onto wouldn't
 * support arbitrary new fields without their own migration anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_step_definitions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('step_key', 60)->unique();
            $table->integer('step_order');
            $table->string('label', 150);
            $table->text('description')->nullable();
            $table->boolean('is_required')->default(true);
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->index('step_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_step_definitions');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
