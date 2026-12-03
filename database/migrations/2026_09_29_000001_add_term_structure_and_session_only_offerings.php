<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backend brief item 9 / B25 (2026-09-28): Certificate and Foundational
 * programmes don't run in semesters, they run per academic session,
 * sometimes a single one-off session. Rather than making `semester_id`
 * nullable throughout `course_offerings`/`grades`/`grade_pull_jobs`/
 * `result_sheets` (a much larger, much riskier change touching the entire
 * results pipeline), a SESSION-structured major program gets exactly one
 * auto-managed covering semester per academic session
 * (SessionSemesterResolver), so every existing semester-keyed table and
 * every existing pull/submit/approve/publish/promotion code path keeps
 * working completely unchanged — the only real difference is that an
 * admin creating an offering (or the frontend resolving one) never has to
 * pick a semester for one of these major programs; it's resolved for them.
 *
 * `is_auto_semester` marks a semester as one of these auto-created rows,
 * so SessionSemesterResolver can find-or-create idempotently and
 * ReadinessService can recognise "this session only ever needed one."
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('major_programs', function (Blueprint $table) {
            $table->enum('term_structure', ['SEMESTER', 'SESSION'])->default('SEMESTER')->after('is_active');
        });

        Schema::table('semesters', function (Blueprint $table) {
            $table->boolean('is_auto_semester')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('semesters', function (Blueprint $table) {
            $table->dropColumn('is_auto_semester');
        });

        Schema::table('major_programs', function (Blueprint $table) {
            $table->dropColumn('term_structure');
        });
    }
};
