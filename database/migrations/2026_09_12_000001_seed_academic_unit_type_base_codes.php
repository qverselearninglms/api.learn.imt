<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * BACKEND_REQUIRED_ENDPOINTS.md §2 names FACULTY/DEPARTMENT/PROGRAM/LEVEL/
 * SEMESTER as the minimum AcademicUnitType seed — the generic AcademicUnit
 * tree (Moodle category sync, the Structure Builder admin UI) has nothing
 * to anchor real Faculty/Department/Program/Level/Semester rows to
 * without these. 2026_08_25_000010 already seeded the *optional*
 * secondary-school types (SECTION/STREAM/TERM/UNMAPPED) but never these 5
 * base ones — this closes that gap. Idempotent (skip-if-exists), same
 * pattern as 2026_08_25_000010.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([
            ['code' => 'FACULTY', 'label' => 'Faculty'],
            ['code' => 'DEPARTMENT', 'label' => 'Department'],
            ['code' => 'PROGRAM', 'label' => 'Program'],
            ['code' => 'LEVEL', 'label' => 'Level'],
            ['code' => 'SEMESTER', 'label' => 'Semester'],
        ] as $type) {
            $exists = DB::table('academic_unit_types')->where('code', $type['code'])->exists();

            if (! $exists) {
                DB::table('academic_unit_types')->insert([
                    'code' => $type['code'],
                    'label' => $type['label'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('academic_unit_types')->whereIn('code', ['FACULTY', 'DEPARTMENT', 'PROGRAM', 'LEVEL', 'SEMESTER'])->delete();
    }
};
