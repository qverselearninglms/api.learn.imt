<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enrollment Drift Check — sandbox/moodle-sync-reconciliation/ENROLLMENT_DRIFT.md.
 * Additive: the existing moodle_sync_enrollments table is untouched — a
 * drift item is a report entry, not a mapping.
 *
 * The design doc's schema is Postgres (CREATE TYPE ... AS ENUM, a partial
 * unique index with a WHERE clause). This codebase is MySQL throughout
 * (every other moodle_sync_* table uses inline enum() columns, matching
 * that convention here) and MySQL has no partial/filtered unique index —
 * the "one live drift per condition" rule is reproduced instead with a
 * generated `live_key` column that is NULL once a row is RESOLVED (MySQL
 * treats each NULL in a unique index as distinct, so any number of
 * RESOLVED rows can share a condition, but only one OPEN/DISMISSED row
 * can hold it at a time).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moodle_enrollment_drift', function (Blueprint $table) {
            $table->increments('id');
            $table->enum('kind', ['MISSING_IN_MOODLE', 'ONLY_IN_MOODLE']);
            $table->enum('status', ['OPEN', 'RESOLVED', 'DISMISSED'])->default('OPEN');
            $table->unsignedInteger('moodle_course_id');
            $table->unsignedInteger('course_offering_id')->nullable();
            $table->unsignedInteger('student_enrollment_id')->nullable();
            $table->unsignedInteger('portal_user_id')->nullable();
            $table->unsignedInteger('moodle_user_id')->nullable();
            $table->json('snapshot');
            $table->dateTime('detected_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedInteger('resolved_by')->nullable();
            $table->enum('resolution', ['RE_ENROLLED', 'UNENROLLED_IN_MOODLE', 'DISMISSED', 'AUTO_CLEARED'])->nullable();
            $table->text('resolution_note')->nullable();
            $this->auditColumns($table);

            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->nullOnDelete();
            $table->foreign('student_enrollment_id')->references('id')->on('student_enrollments')->nullOnDelete();
            $table->foreign('portal_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();
            $table->index('moodle_course_id');
            $table->index('status');
            $table->index('kind');
        });

        DB::statement("
            ALTER TABLE moodle_enrollment_drift
            ADD COLUMN live_key VARCHAR(191)
                GENERATED ALWAYS AS (
                    CASE WHEN status = 'RESOLVED' THEN NULL ELSE
                        CONCAT(moodle_course_id, ':', kind, ':', COALESCE(student_enrollment_id, 0), ':', COALESCE(moodle_user_id, 0))
                    END
                ) VIRTUAL,
            ADD UNIQUE INDEX one_live_drift_per_condition (live_key)
        ");

        // The doc's CHECK (kind matches the non-null id column) can't be
        // added here: MySQL 8 refuses a CHECK constraint on a column that's
        // also the target of an ON DELETE SET NULL foreign key action
        // (error 3823 — the FK's SET NULL could violate the CHECK). Kept as
        // an application-level invariant instead — EnrollmentDriftService
        // always sets student_enrollment_id for MISSING_IN_MOODLE and
        // moodle_user_id for ONLY_IN_MOODLE, never the other way round.

        Schema::create('moodle_enrollment_drift_scans', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status', 12); // RUNNING | COMPLETED | FAILED
            $table->unsignedInteger('courses_total');
            $table->unsignedInteger('courses_checked')->default(0);
            $table->unsignedInteger('started_by')->nullable(); // null = scheduler-started
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->text('error')->nullable();

            $table->foreign('started_by')->references('id')->on('users')->nullOnDelete();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_enrollment_drift_scans');
        Schema::dropIfExists('moodle_enrollment_drift');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
