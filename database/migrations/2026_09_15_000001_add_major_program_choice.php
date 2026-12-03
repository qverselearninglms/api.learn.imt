<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A16, "Backend Work Still Needed" (2026-09-15) — the MAJOR_PROGRAM_CHOICE
 * stage runs BEFORE PROGRAM_CHOICE in the sequence, so an applicant can
 * submit it against the same (user, session) row in admission_program_choices
 * before program_id/entry_mode are known at all — those two, previously
 * NOT NULL, become nullable so that first-half-only row is legal.
 * study_mode already has a default, so it's untouched. Same
 * insert-then-fill-in pattern as Program Structure Depth's
 * admissions.session_id/level_id going nullable earlier this project.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE admission_program_choices MODIFY program_id INT UNSIGNED NULL');
        DB::statement("ALTER TABLE admission_program_choices MODIFY entry_mode ENUM('UTME','DIRECT_ENTRY','TRANSFER') NULL");

        Schema::table('admission_program_choices', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('session_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->index('major_program_id');
        });
    }

    public function down(): void
    {
        Schema::table('admission_program_choices', function (Blueprint $table) {
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });

        DB::statement("ALTER TABLE admission_program_choices MODIFY entry_mode ENUM('UTME','DIRECT_ENTRY','TRANSFER') NOT NULL");
        DB::statement('ALTER TABLE admission_program_choices MODIFY program_id INT UNSIGNED NOT NULL');
    }
};
