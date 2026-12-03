<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Program Structure Depth — sandbox/program-structure-depth/ (README.md,
 * SCHEMA_CHANGES.md, API_CONTRACTS.md). BACKEND_WORK_STILL_NEEDED
 * (2026-09-14) A2. Makes Level (and, for CERTIFICATE, Session) optional
 * per Program.programCategory instead of hardcoded everywhere, and adds
 * Cohort — Certificate's replacement for Session/Semester/Level (seasonal
 * intake batches around professional-body exam sittings, not tied to the
 * institution's single active AcademicSession).
 *
 * Doctrine DBAL isn't installed (established earlier this session), so
 * nullability changes on existing columns use raw MODIFY statements
 * rather than Schema::table()->change() — same approach as
 * 2026_09_14_000001_add_removed_in_moodle_to_sync_tables.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohorts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('program_id');
            $table->string('code', 50);
            $table->string('name', 200);
            $table->date('start_date');
            $table->date('end_date');
            $table->date('exam_window_start')->nullable();
            $table->date('exam_window_end')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->enum('status', ['OPEN', 'IN_PROGRESS', 'EXAM_WINDOW', 'CLOSED', 'CERTIFIED', 'CANCELLED'])->default('OPEN');
            $this->auditColumns($table);

            $table->foreign('program_id')->references('id')->on('programs');
            $table->unique(['program_id', 'code']);
            $table->index('status');
        });

        Schema::table('programs', function (Blueprint $table) {
            // README.md §4.D — the lowest Level a fresh admission offer can
            // target for this program; null = no restriction (today's
            // behavior). Only meaningful for the Level-using categories.
            $table->unsignedInteger('entry_level_id')->nullable()->after('grading_scheme_id');
            $table->foreign('entry_level_id')->references('id')->on('levels')->nullOnDelete();
        });

        Schema::table('students', function (Blueprint $table) {
            $table->unsignedInteger('current_cohort_id')->nullable()->after('current_level_id');
            $table->foreign('current_cohort_id')->references('id')->on('cohorts')->nullOnDelete();
        });

        Schema::table('admissions', function (Blueprint $table) {
            $table->unsignedInteger('cohort_id')->nullable()->after('session_id');
            $table->foreign('cohort_id')->references('id')->on('cohorts')->nullOnDelete();
        });

        // MODIFY, not a fresh ->nullable() column def, since these already
        // exist as NOT NULL — every existing Degree/Postgraduate/Diploma/
        // Secondary-School/Part-Time/Foundational row already has real
        // values here and is completely unaffected; only newly-created
        // CERTIFICATE rows will ever have these null.
        DB::statement('ALTER TABLE courses MODIFY level_id INT UNSIGNED NULL');
        DB::statement('ALTER TABLE students MODIFY current_level_id INT UNSIGNED NULL');
        DB::statement('ALTER TABLE admissions MODIFY level_id INT UNSIGNED NULL');
        DB::statement('ALTER TABLE admissions MODIFY session_id INT UNSIGNED NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE admissions MODIFY session_id INT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE admissions MODIFY level_id INT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE students MODIFY current_level_id INT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE courses MODIFY level_id INT UNSIGNED NOT NULL');

        Schema::table('admissions', function (Blueprint $table) {
            $table->dropForeign(['cohort_id']);
            $table->dropColumn('cohort_id');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropForeign(['current_cohort_id']);
            $table->dropColumn('current_cohort_id');
        });

        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['entry_level_id']);
            $table->dropColumn('entry_level_id');
        });

        Schema::dropIfExists('cohorts');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
