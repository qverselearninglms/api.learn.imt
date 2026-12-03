<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Multi-Structure Portal restructure, README.md §10/§11. Seed data needed
 * for the WAEC secondary-school path to actually be usable (confirmed a
 * real near-term need for this build, not just future-proofing):
 *
 *  - AcademicUnitType rows for SECTION/STREAM/TERM (secondary school's
 *    pure structural nodes, no dedicated table) + UNMAPPED (placeholder
 *    type for a pulled Moodle category with no resolvable idnumber —
 *    see MoodleSyncService::syncPulledCategory()).
 *  - The institution's default GradingScheme row ("University 5-Point
 *    GPA") — exists for GET /grading-schemes listing/UI-selection
 *    symmetry only. Existing grade_scales rows stay grading_scheme_id =
 *    NULL per SCHEMA_CHANGES.md §5 ("leave existing rows as null, they
 *    still work") — they are NOT re-pointed at this row's id. See
 *    GradingEngineService::computeScore()'s docblock for how this
 *    specific row's id is normalized back to null so assigning it to a
 *    Program explicitly still resolves against the real (null-scoped)
 *    scale rows instead of finding nothing.
 *  - The WAEC 9-Point Scale GradingScheme + its 9 GradeScale rows.
 *  - JSS1-3 / SS1-3 Level rows, numeric_value 701-706 — chosen to sit
 *    well clear of this app's existing 100/200/300/400/500-style degree
 *    Level numeric_values (levels.numeric_value is globally unique).
 *
 * A migration rather than a seeder for the same reason as
 * ...000009 — deploy.sh runs `php artisan migrate --force` unattended
 * and only ever seeds RoleSeeder, so a plain seeder here would need a
 * deploy.sh change to ever actually run in production. Idempotent
 * (firstOrCreate/updateOrCreate throughout) — safe if this migration is
 * ever re-run against a database that already has this data.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $typeIds = [];
        foreach ([
            ['code' => 'SECTION', 'label' => 'Section'],
            ['code' => 'STREAM', 'label' => 'Stream'],
            ['code' => 'TERM', 'label' => 'Term'],
            ['code' => 'UNMAPPED', 'label' => 'Unmapped (pending manual resolution)'],
        ] as $type) {
            $existing = DB::table('academic_unit_types')->where('code', $type['code'])->first();
            $typeIds[$type['code']] = $existing?->id ?? DB::table('academic_unit_types')->insertGetId([
                'code' => $type['code'],
                'label' => $type['label'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $defaultSchemeId = DB::table('grading_schemes')->where('name', 'University 5-Point GPA')->value('id');
        if ($defaultSchemeId === null) {
            $defaultSchemeId = DB::table('grading_schemes')->insertGetId([
                'name' => 'University 5-Point GPA',
                'scheme_type' => 'CREDIT_WEIGHTED_GPA',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $waecSchemeId = DB::table('grading_schemes')->where('name', 'WAEC 9-Point Scale')->value('id');
        if ($waecSchemeId === null) {
            $waecSchemeId = DB::table('grading_schemes')->insertGetId([
                'name' => 'WAEC 9-Point Scale',
                'scheme_type' => 'SIMPLE_AVERAGE',
                'pass_mark' => 40.00,
                'ca_weight_percent' => 30,
                'exam_weight_percent' => 70,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ([
                ['grade' => 'A1', 'min' => 75.00, 'max' => 100.00, 'description' => 'Excellent'],
                ['grade' => 'B2', 'min' => 70.00, 'max' => 74.99, 'description' => 'Very Good'],
                ['grade' => 'B3', 'min' => 65.00, 'max' => 69.99, 'description' => 'Good'],
                ['grade' => 'C4', 'min' => 60.00, 'max' => 64.99, 'description' => 'Credit'],
                ['grade' => 'C5', 'min' => 55.00, 'max' => 59.99, 'description' => 'Credit'],
                ['grade' => 'C6', 'min' => 50.00, 'max' => 54.99, 'description' => 'Credit'],
                ['grade' => 'D7', 'min' => 45.00, 'max' => 49.99, 'description' => 'Pass'],
                ['grade' => 'E8', 'min' => 40.00, 'max' => 44.99, 'description' => 'Pass'],
                ['grade' => 'F9', 'min' => 0.00, 'max' => 39.99, 'description' => 'Fail'],
            ] as $scale) {
                DB::table('grade_scales')->updateOrInsert(
                    ['grading_scheme_id' => $waecSchemeId, 'grade' => $scale['grade']],
                    ['min_score' => $scale['min'], 'max_score' => $scale['max'], 'grade_point' => null, 'description' => $scale['description'], 'created_at' => $now, 'updated_at' => $now]
                );
            }
        }

        foreach ([
            ['name' => 'JSS1', 'numeric_value' => 701],
            ['name' => 'JSS2', 'numeric_value' => 702],
            ['name' => 'JSS3', 'numeric_value' => 703],
            ['name' => 'SS1', 'numeric_value' => 704],
            ['name' => 'SS2', 'numeric_value' => 705],
            ['name' => 'SS3', 'numeric_value' => 706],
        ] as $level) {
            DB::table('levels')->updateOrInsert(
                ['name' => $level['name']],
                ['numeric_value' => $level['numeric_value'], 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    public function down(): void
    {
        DB::table('levels')->whereIn('name', ['JSS1', 'JSS2', 'JSS3', 'SS1', 'SS2', 'SS3'])->delete();
        DB::table('grade_scales')->whereIn('grading_scheme_id', DB::table('grading_schemes')->where('name', 'WAEC 9-Point Scale')->pluck('id'))->delete();
        DB::table('grading_schemes')->whereIn('name', ['WAEC 9-Point Scale', 'University 5-Point GPA'])->delete();
        DB::table('academic_unit_types')->whereIn('code', ['SECTION', 'STREAM', 'TERM', 'UNMAPPED'])->delete();
    }
};
