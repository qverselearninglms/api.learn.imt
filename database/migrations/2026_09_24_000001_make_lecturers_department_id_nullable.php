<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Direct request, 2026-09-24: "the programmes do not have the same
 * structure on moodle... some do not have faculties and some do not
 * have departments, so the form should be dynamic and in sync with
 * their exact structure." Confirmed against the real schema: Program
 * (programs.department_id) and Department (departments.faculty_id)
 * are ALREADY nullable — a Program can attach directly under a Faculty
 * or a MajorProgram, skipping Department entirely (built for the
 * Multi-Structure Portal restructure). Lecturer was the one link in
 * this chain still hard-requiring a Department — a Certificate/
 * Foundational-style major program whose real structure has no
 * Department layer at all had no valid value to give it. No raw
 * doctrine/dbal MODIFY needed — this codebase's own established
 * convention for a plain NOT NULL -> NULL relax (see
 * 2026_09_17_000001_relax_student_bio_data_for_process_less_registration.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE lecturers MODIFY department_id INT UNSIGNED NULL');
    }

    public function down(): void
    {
        // Not reversible in general — real production data may already
        // have NULL department_id rows by the time this would run in
        // reverse, same caveat the bio-data relax migration's own
        // down() carries.
        DB::statement('ALTER TABLE lecturers MODIFY department_id INT UNSIGNED NOT NULL');
    }
};
