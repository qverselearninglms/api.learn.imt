<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payment routing (proposal, 2026-09-29) §2 — per-major-program gateway routing, plus the institution default and an append-only history. */
return new class extends Migration
{
    public function up(): void
    {
        // Defensive: a prior deploy attempt failed partway through this
        // exact migration twice (confirmed 2026-10-03, two separate CI
        // runs — see the dropped generated-column approach below for
        // why) — the table's CREATE committed each time even though the
        // overall migrate command exited non-zero (MySQL DDL isn't
        // transactional), so this migration was never recorded as run.
        // Safe to drop and recreate — nothing real ever depended on it.
        Schema::dropIfExists('gateway_assignment_history');
        Schema::dropIfExists('major_program_gateway_assignments');

        // Confirmed live 2026-10-03 (two real CI failures): this
        // environment's MySQL cannot combine a STORED generated column
        // with a foreign key on the same table AT ALL, in either order —
        // first attempt added the FKs then the generated column (error
        // 1215 on the generated column's own ALTER); second attempt
        // added the generated column first, then the FKs (error 1215 on
        // the FK's ALTER instead). So the originally-designed DB-level
        // "exactly one NULL (institution-default) row" constraint via a
        // generated scope_key column — see the proposal's own
        // SCHEMA_CHANGES.md — isn't portable here. Dropped entirely;
        // enforced in GatewayAssignmentService::setDefault()/
        // setAssignment() instead, both of which already use
        // firstOrNew(['major_program_id' => ...]) and so can never
        // create a second default row through the service layer (the
        // only way this table is ever written to).
        Schema::create('major_program_gateway_assignments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->nullable(); // NULL = institution default
            $table->unsignedInteger('gateway_id')->nullable(); // NULL on a program row = use the default
            $table->unsignedInteger('fallback_gateway_id')->nullable();
            $table->boolean('auto_failover')->default(false);
            $table->boolean('failover_active')->default(false);
            $table->unsignedInteger('updated_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('major_program_id')->references('id')->on('major_programs')->cascadeOnDelete();
            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->nullOnDelete();
            $table->foreign('fallback_gateway_id')->references('id')->on('payment_gateways')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('gateway_assignment_history', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('major_program_id')->nullable(); // NULL = the default
            $table->unsignedInteger('from_gateway_id')->nullable();
            $table->unsignedInteger('to_gateway_id')->nullable();
            $table->string('reason', 500);
            $table->enum('trigger', ['MANUAL', 'AUTO_FAILOVER']);
            $table->unsignedInteger('changed_by')->nullable(); // NULL for AUTO_FAILOVER
            $table->dateTime('changed_at');

            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->foreign('from_gateway_id')->references('id')->on('payment_gateways')->nullOnDelete();
            $table->foreign('to_gateway_id')->references('id')->on('payment_gateways')->nullOnDelete();
            $table->foreign('changed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['major_program_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_assignment_history');
        Schema::dropIfExists('major_program_gateway_assignments');
    }
};
