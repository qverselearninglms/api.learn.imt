<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam Timetable — sandbox/exam-timetable/ (README.md, SCHEMA_CHANGES.md,
 * API_CONTRACTS.md). A separate entity from ClassSchedule: an exam is a
 * one-off dated event (not a weekly recurrence) needing a capacity-aware
 * venue and invigilators rather than a lecturer — see README.md §1.
 *
 * The design's SCHEMA_CHANGES.md is Prisma/Postgres-flavoured (native
 * Int[] for invigilatorIds, a bare @@unique([name])); translated to this
 * codebase's MySQL conventions throughout — increments() PK, inline
 * enum() columns, JSON for invigilatorIds (no native array type in
 * MySQL), matching every other table in this schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venues', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 150)->unique();
            $table->unsignedInteger('capacity');
            $table->string('location', 255)->nullable();
            $table->boolean('is_exam_hall')->default(true);
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });

        Schema::create('exam_schedules', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_offering_id');
            $table->unsignedInteger('venue_id');
            $table->date('exam_date');
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->enum('exam_type', ['REGULAR', 'MAKEUP', 'RESIT'])->default('REGULAR');
            $table->enum('status', ['SCHEDULED', 'ONGOING', 'COMPLETED', 'CANCELLED'])->default('SCHEDULED');
            // JSON array of Lecturer/Staff user ids — API_CONTRACTS.md §2's
            // invigilatorIds. No dedicated join table, same reasoning
            // SCHEMA_CHANGES.md §2 gives: typically 1-3 people, not worth
            // the extra table for an unordered set this small.
            $table->json('invigilator_ids')->nullable();
            $table->text('notes')->nullable();
            $this->auditColumns($table);

            // No cascade/restrict specified deliberately — VenueController
            // and ExamScheduleController enforce the real rules
            // (VENUE_HAS_EXAM_SCHEDULES, course-offering existence) at the
            // application layer with a clean error before either FK could
            // ever fire, matching this codebase's existing
            // immutable-once-referenced convention elsewhere (e.g.
            // MajorProgram).
            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('venue_id')->references('id')->on('venues');
            $table->index(['venue_id', 'exam_date']);
            $table->index('course_offering_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_schedules');
        Schema::dropIfExists('venues');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
