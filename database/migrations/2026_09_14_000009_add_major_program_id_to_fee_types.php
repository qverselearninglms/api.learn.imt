<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A12, "Backend Work Still Needed" (2026-09-14) — FeeType.majorProgramId.
 * Nullable: null = institution-wide fee (today's exact behavior, and still
 * the right value for APPLICATION/ACCEPTANCE fees which predate any
 * program choice). Non-null scopes the fee to one major program;
 * GET /fees/types?majorProgramId= resolves that major program's own fees
 * plus the institution-wide (null) ones — most-specific-plus-global, same
 * pattern as sessions/user_roles in the original Major-Program Scoping
 * rollout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_types', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('level_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->index('major_program_id');
        });
    }

    public function down(): void
    {
        Schema::table('fee_types', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
