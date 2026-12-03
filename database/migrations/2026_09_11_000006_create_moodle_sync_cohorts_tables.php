<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Program Platform §C — a cohort is not a new concept, it's
 * Program + AcademicSession(+Level), pushed to Moodle as a real
 * core_cohort so a shared course (orientation, a shared semester-one
 * course) can use Moodle's native "Cohort sync" enrolment method for
 * auto-enrol/auto-unenrol. Same idnumber-keyed mapping pattern as the
 * existing moodle_sync_categories — idnumber itself is computed at call
 * time ("program:{id}:session:{id}[:level:{id}]"), never persisted, same
 * as that table's precedent.
 *
 * moodle_sync_cohort_members is a deliberate addition beyond the design
 * doc's literal schema — Moodle's core cohort web services have no "get
 * current members" call, so reconciling ("sync-members diffs against
 * Moodle's actual membership") isn't achievable without either that
 * missing call or a local record of what we last told Moodle. This table
 * is that local record, used only to compute the add/remove diff — never
 * as a course-access source of truth (Moodle's own cohort-sync enrolment
 * method remains that).
 *
 * The unique index's auto-generated name
 * ("moodle_sync_cohorts_program_id_academic_session_id_level_id_unique")
 * is 67 characters, over MySQL's 64-char identifier limit — first deploy
 * attempt of this migration failed on it, after the CREATE TABLE itself
 * had already succeeded (Laravel emits the unique index as a separate
 * ALTER TABLE after CREATE). Rewritten to be retry-safe: table creation
 * and the index are now separately guarded by existence checks, same
 * pattern as 2026_09_10_000001_composite_unique_moodle_sync_assessments.php.
 */
return new class extends Migration
{
    private const INDEX_NAME = 'moodle_sync_cohorts_program_session_level_unique';

    public function up(): void
    {
        if (! Schema::hasTable('moodle_sync_cohorts')) {
            Schema::create('moodle_sync_cohorts', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('program_id');
                $table->unsignedInteger('academic_session_id');
                $table->unsignedInteger('level_id')->nullable();
                $table->unsignedInteger('moodle_cohort_id')->nullable();
                $table->string('name');
                $table->enum('sync_status', ['PENDING', 'SYNCED', 'FAILED', 'STALE'])->default('PENDING');
                $table->text('sync_error')->nullable();
                $table->dateTime('last_sync_at')->nullable();
                $this->auditColumns($table);

                $table->foreign('program_id')->references('id')->on('programs')->cascadeOnDelete();
                $table->foreign('academic_session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
                $table->foreign('level_id')->references('id')->on('levels')->nullOnDelete();
                $table->index('sync_status');
            });
        }

        if (! $this->indexExists(self::INDEX_NAME)) {
            Schema::table('moodle_sync_cohorts', function (Blueprint $table) {
                $table->unique(['program_id', 'academic_session_id', 'level_id'], self::INDEX_NAME);
            });
        }

        if (! Schema::hasTable('moodle_sync_cohort_members')) {
            Schema::create('moodle_sync_cohort_members', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('moodle_sync_cohort_id');
                $table->unsignedInteger('moodle_sync_user_id');
                $table->dateTime('created_at')->useCurrent();

                $table->foreign('moodle_sync_cohort_id')->references('id')->on('moodle_sync_cohorts')->cascadeOnDelete();
                $table->foreign('moodle_sync_user_id')->references('id')->on('moodle_sync_users')->cascadeOnDelete();
                // Explicit short name - the auto-generated one
                // ("moodle_sync_cohort_members_moodle_sync_cohort_id_moodle_sync_user_id_unique")
                // is 77 characters, over MySQL's 64-char limit, same problem
                // moodle_sync_cohorts' own index hit above.
                $table->unique(['moodle_sync_cohort_id', 'moodle_sync_user_id'], 'moodle_sync_cohort_members_cohort_user_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_sync_cohort_members');
        Schema::dropIfExists('moodle_sync_cohorts');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }

    private function indexExists(string $indexName): bool
    {
        return collect(DB::select('SHOW INDEX FROM moodle_sync_cohorts WHERE Key_name = ?', [$indexName]))->isNotEmpty();
    }
};
