<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Major-Program Scoping, README.md §4.A/§4.E. Seeds the initial
 * MajorProgram rows (matching the design doc's suggested top-level Moodle
 * category groupings), backfills every existing Program row's
 * major_program_id from its program_category as a starting default (the
 * doc's own words: "a reasonable default, not a permanent 1:1 lock" — an
 * admin can re-assign any program afterward), and adds the MAJOR_PROGRAM
 * academic_unit_type code so §4.E's Moodle root-category work has
 * somewhere to anchor without a schema change.
 *
 * Mapping (program_category -> major_program code) is this migration's own
 * judgment call, not dictated by the design doc (which only named 4
 * example codes, not a mapping table): DEGREE/POSTGRADUATE -> Degree
 * Programmes, CERTIFICATE/DIPLOMA -> Certificate Programmes,
 * SECONDARY_SCHOOL/FOUNDATIONAL -> Foundational/JUPEB Programmes,
 * PART_TIME -> Part-Time Programmes. Safe to re-map per-program later; this
 * is a day-one default, not a lock-in.
 */
return new class extends Migration
{
    private const MAJOR_PROGRAMS = [
        ['code' => 'DEGREE_PROGRAMMES', 'name' => 'Degree Programmes'],
        ['code' => 'PART_TIME_PROGRAMMES', 'name' => 'Part-Time Programmes'],
        ['code' => 'FOUNDATIONAL_JUPEB_PROGRAMMES', 'name' => 'Foundational/JUPEB Programmes'],
        ['code' => 'CERTIFICATE_PROGRAMMES', 'name' => 'Certificate Programmes'],
    ];

    private const CATEGORY_TO_MAJOR_PROGRAM = [
        'DEGREE' => 'DEGREE_PROGRAMMES',
        'POSTGRADUATE' => 'DEGREE_PROGRAMMES',
        'CERTIFICATE' => 'CERTIFICATE_PROGRAMMES',
        'DIPLOMA' => 'CERTIFICATE_PROGRAMMES',
        'SECONDARY_SCHOOL' => 'FOUNDATIONAL_JUPEB_PROGRAMMES',
        'FOUNDATIONAL' => 'FOUNDATIONAL_JUPEB_PROGRAMMES',
        'PART_TIME' => 'PART_TIME_PROGRAMMES',
    ];

    public function up(): void
    {
        $now = now();
        $idByCode = [];

        foreach (self::MAJOR_PROGRAMS as $row) {
            $existing = DB::table('major_programs')->where('code', $row['code'])->first();
            $idByCode[$row['code']] = $existing?->id ?? DB::table('major_programs')->insertGetId([
                'code' => $row['code'],
                'name' => $row['name'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (self::CATEGORY_TO_MAJOR_PROGRAM as $category => $majorProgramCode) {
            DB::table('programs')
                ->where('program_category', $category)
                ->whereNull('major_program_id')
                ->update(['major_program_id' => $idByCode[$majorProgramCode]]);
        }

        $exists = DB::table('academic_unit_types')->where('code', 'MAJOR_PROGRAM')->exists();
        if (! $exists) {
            DB::table('academic_unit_types')->insert([
                'code' => 'MAJOR_PROGRAM',
                'label' => 'Major Program',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('academic_unit_types')->where('code', 'MAJOR_PROGRAM')->delete();

        DB::table('programs')
            ->whereIn('major_program_id', DB::table('major_programs')->whereIn('code', array_column(self::MAJOR_PROGRAMS, 'code'))->pluck('id'))
            ->update(['major_program_id' => null]);

        DB::table('major_programs')->whereIn('code', array_column(self::MAJOR_PROGRAMS, 'code'))->delete();
    }
};
