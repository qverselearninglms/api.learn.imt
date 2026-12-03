<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Direct product confirmation, 2026-09-17: "That application form was
 * purposely removed so when they are done with their tuition, their status
 * should be changed from applicant to student." Certificate's admission
 * PROCESS sequence (CHOICE_PROGRAM -> ACCESS_FEE -> TUITION_PAYMENT ->
 * COMPLETED) deliberately never includes a step that collects an
 * applicant's date of birth, gender, state/LGA of origin, guardian/next-
 * of-kin details, etc. — that's real, intended behavior, not a
 * misconfiguration. StudentCreationService::createFromAdmission() (the
 * only thing that promotes an applicant to a Student on tuition payment)
 * previously required all of this, sourced exclusively from a formal
 * AdmissionApplication row that a Certificate applicant never creates —
 * meaning every Certificate applicant who fully paid was silently stuck as
 * "Applicant" forever, confirmed live (Emelda Ogayi, real account, real
 * tuition payment, "Access Restricted" on /student/courses).
 *
 * Relaxes exactly the columns createFromAdmission() previously required
 * unconditionally to nullable, so StudentCreationService's new
 * createFromProgramChoice() fallback (used when no formal Admission
 * exists) can create a real, valid Student row with these left null rather
 * than needing to fabricate plausible-looking but false data for fields
 * like gender or date of birth. Every existing Degree/Part-Time/
 * Foundational student (created via the full AdmissionApplication path)
 * already has real values here and is completely unaffected — this only
 * ever produces a null for a NEWLY-created Certificate-track student going
 * forward.
 *
 * Doctrine DBAL isn't installed (established earlier this session, see
 * 2026_09_14_000005_program_structure_depth.php's own note) — nullability
 * changes on existing columns use raw MODIFY statements rather than
 * Schema::table()->change(), same approach as that migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE students MODIFY date_of_birth DATETIME NULL');
        DB::statement("ALTER TABLE students MODIFY gender ENUM('MALE', 'FEMALE') NULL");
        DB::statement('ALTER TABLE students MODIFY state_of_origin VARCHAR(50) NULL');
        DB::statement('ALTER TABLE students MODIFY lga_of_origin VARCHAR(100) NULL');
        DB::statement('ALTER TABLE students MODIFY permanent_address TEXT NULL');
        DB::statement('ALTER TABLE students MODIFY contact_address TEXT NULL');
        DB::statement('ALTER TABLE students MODIFY guardian_name VARCHAR(200) NULL');
        DB::statement('ALTER TABLE students MODIFY guardian_phone VARCHAR(20) NULL');
        DB::statement('ALTER TABLE students MODIFY guardian_address TEXT NULL');
    }

    public function down(): void
    {
        // Not reversible in general — a Certificate student created after
        // up() may genuinely have NULLs in these columns now, which a
        // blind NOT NULL revert would fail against. Down migrations on
        // this table are not expected to run against real production data
        // that has already used the relaxed schema.
        DB::statement("ALTER TABLE students MODIFY guardian_address TEXT NOT NULL");
        DB::statement("ALTER TABLE students MODIFY guardian_phone VARCHAR(20) NOT NULL");
        DB::statement("ALTER TABLE students MODIFY guardian_name VARCHAR(200) NOT NULL");
        DB::statement("ALTER TABLE students MODIFY contact_address TEXT NOT NULL");
        DB::statement("ALTER TABLE students MODIFY permanent_address TEXT NOT NULL");
        DB::statement("ALTER TABLE students MODIFY lga_of_origin VARCHAR(100) NOT NULL");
        DB::statement("ALTER TABLE students MODIFY state_of_origin VARCHAR(50) NOT NULL");
        DB::statement("ALTER TABLE students MODIFY gender ENUM('MALE', 'FEMALE') NOT NULL");
        DB::statement('ALTER TABLE students MODIFY date_of_birth DATETIME NOT NULL');
    }
};
