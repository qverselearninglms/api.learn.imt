<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Multi-Structure Portal restructure, SCHEMA_CHANGES.md §1. Adds SUBJECT
 * (secondary-school WAEC/NECO subject) and RESEARCH_PROJECT
 * (thesis/dissertation/final-year project) to courses.course_type.
 * Raw SQL rather than Blueprint::change() — Doctrine DBAL maps MySQL
 * ENUM to a generic string type and doesn't reliably round-trip an enum's
 * value list back through ->change(), so a plain ALTER TABLE MODIFY is
 * both simpler and the only way guaranteed not to silently widen the
 * column to VARCHAR and drop the constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE courses MODIFY course_type ENUM('GENERAL', 'FACULTY', 'DEPARTMENTAL', 'ELECTIVE', 'SUBJECT', 'RESEARCH_PROJECT') NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement(
            "ALTER TABLE courses MODIFY course_type ENUM('GENERAL', 'FACULTY', 'DEPARTMENTAL', 'ELECTIVE') NOT NULL"
        );
    }
};
