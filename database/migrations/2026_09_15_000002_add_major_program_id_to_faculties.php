<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A17, "Backend Work Still Needed" (2026-09-15) — Faculty.majorProgramId.
 * A Faculty's major-program membership is normally DERIVED bottom-up
 * (Faculty -> Department -> Program.majorProgramId, already live) —
 * this is an ADDITIONAL, more specific override for a Faculty that has
 * no Departments/Programs yet (so nothing to derive from) but still
 * needs to be grouped under a major program immediately — e.g.
 * resolving a Moodle category that's itself Faculty-shaped and sits
 * directly under a major-program root. Nullable: null = fall back to
 * the derived computation (today's exact behavior).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculties', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('phone_number');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->index('major_program_id');
        });
    }

    public function down(): void
    {
        Schema::table('faculties', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
    }
};
