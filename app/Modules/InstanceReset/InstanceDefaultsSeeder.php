<?php

namespace App\Modules\InstanceReset;

use App\Modules\Admission\Services\StandardAdmissionForm;
use App\Modules\Notification\Support\WelcomeEmailTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Instance reset (proposal, 2026-10-05) §5, BACKEND_HANDOFF.md §5 — one
 * idempotent seeder for every RESET table, used by the reset job after it
 * clears a table in this list, and safe to run standalone (a fresh
 * install, or `php artisan instance-reset:reseed`). Upserts by natural key
 * throughout, so it's also safe to run against a database that already
 * has this data (same discipline as the migrations this data was lifted
 * from — see each method's own docblock for its source).
 *
 * Admission form questions are re-seeded too (since 2026-11-19): every
 * FORM step left with no questions gets the standard set
 * (StandardAdmissionForm, the same set Polynek has). Before that, a reset
 * left every step of the application form empty. Notification templates
 * other than the welcome email (see WelcomeEmailTemplate) have no default
 * set, so a reset simply clears them, matching TABLE_AUDIT.md's Q8.
 */
class InstanceDefaultsSeeder
{
    public function run(array $tables): void
    {
        $now = now();

        if (in_array('academic_unit_types', $tables, true)) {
            $this->seedAcademicUnitTypes($now);
        }
        if (in_array('grading_schemes', $tables, true) || in_array('grade_scales', $tables, true)) {
            $this->seedGradingSchemesAndScales($now);
        }
        if (in_array('levels', $tables, true)) {
            $this->seedLevels($now);
        }
        if (in_array('admission_step_definitions', $tables, true)) {
            $this->seedAdmissionSteps($now);
        }
        if (in_array('feature_flags', $tables, true)) {
            $this->resetFeatureFlags($now);
        }
        if (in_array('settings', $tables, true)) {
            $this->resetSettings($now);
        }
        if (in_array('notification_templates', $tables, true)) {
            // The invitation email is a system default, not institution
            // content: without it no one can be invited after a reset.
            WelcomeEmailTemplate::ensure();
        }
        if (in_array('admission_step_definitions', $tables, true) || in_array('admission_form_fields', $tables, true)) {
            // Every FORM step left with no questions gets the standard ones.
            StandardAdmissionForm::fillEmptySteps();
        }
    }

    /** database/migrations/2026_09_12_000001_seed_academic_unit_type_base_codes.php + .../2026_08_25_000010_.../2026_09_12_000007 (MAJOR_PROGRAM). */
    private function seedAcademicUnitTypes($now): void
    {
        foreach ([
            ['code' => 'FACULTY', 'label' => 'Faculty'],
            ['code' => 'DEPARTMENT', 'label' => 'Department'],
            ['code' => 'PROGRAM', 'label' => 'Program'],
            ['code' => 'LEVEL', 'label' => 'Level'],
            ['code' => 'SEMESTER', 'label' => 'Semester'],
            ['code' => 'SECTION', 'label' => 'Section'],
            ['code' => 'STREAM', 'label' => 'Stream'],
            ['code' => 'TERM', 'label' => 'Term'],
            ['code' => 'UNMAPPED', 'label' => 'Unmapped (pending manual resolution)'],
            ['code' => 'MAJOR_PROGRAM', 'label' => 'Major Program'],
        ] as $type) {
            DB::table('academic_unit_types')->updateOrInsert(
                ['code' => $type['code']],
                ['label' => $type['label'], 'updated_at' => $now, 'created_at' => $now]
            );
        }
    }

    /** database/migrations/2026_08_25_000010_seed_academic_structure_and_grading_defaults.php + 2026_09_12_000002_seed_default_grade_scale.php. */
    private function seedGradingSchemesAndScales($now): void
    {
        $defaultSchemeId = DB::table('grading_schemes')->where('name', 'University 5-Point GPA')->value('id');
        if ($defaultSchemeId === null) {
            DB::table('grading_schemes')->insert([
                'name' => 'University 5-Point GPA', 'scheme_type' => 'CREDIT_WEIGHTED_GPA', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $waecSchemeId = DB::table('grading_schemes')->where('name', 'WAEC 9-Point Scale')->value('id');
        if ($waecSchemeId === null) {
            $waecSchemeId = DB::table('grading_schemes')->insertGetId([
                'name' => 'WAEC 9-Point Scale', 'scheme_type' => 'SIMPLE_AVERAGE', 'pass_mark' => 40.00,
                'ca_weight_percent' => 30, 'exam_weight_percent' => 70, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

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

        // Legacy NULL-scheme 5-point bands (2026_09_12_000002) — pre-existing
        // Grade rows with no grading_scheme_id still resolve against these.
        foreach ([
            ['grade' => 'A', 'min' => 70.00, 'max' => 100.00, 'point' => 5.00, 'description' => 'Excellent'],
            ['grade' => 'B', 'min' => 60.00, 'max' => 69.99, 'point' => 4.00, 'description' => 'Very Good'],
            ['grade' => 'C', 'min' => 50.00, 'max' => 59.99, 'point' => 3.00, 'description' => 'Good'],
            ['grade' => 'D', 'min' => 45.00, 'max' => 49.99, 'point' => 2.00, 'description' => 'Pass'],
            ['grade' => 'E', 'min' => 40.00, 'max' => 44.99, 'point' => 1.00, 'description' => 'Weak Pass'],
            ['grade' => 'F', 'min' => 0.00, 'max' => 39.99, 'point' => 0.00, 'description' => 'Fail'],
        ] as $scale) {
            DB::table('grade_scales')->updateOrInsert(
                ['grading_scheme_id' => null, 'grade' => $scale['grade']],
                ['min_score' => $scale['min'], 'max_score' => $scale['max'], 'grade_point' => $scale['point'], 'description' => $scale['description'], 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    /**
     * database/migrations/2026_08_25_000010_....php — only the secondary-
     * school JSS1-3/SS1-3 levels are a confirmed system default
     * (numeric_value 701-706, deliberately clear of degree-level numbering).
     * The 100-600 degree levels have no seed migration anywhere in this
     * codebase (TABLE_AUDIT.md Q4) — real per-institution data, not
     * re-created here.
     */
    private function seedLevels($now): void
    {
        foreach ([
            ['name' => 'JSS1', 'numeric_value' => 701], ['name' => 'JSS2', 'numeric_value' => 702], ['name' => 'JSS3', 'numeric_value' => 703],
            ['name' => 'SS1', 'numeric_value' => 704], ['name' => 'SS2', 'numeric_value' => 705], ['name' => 'SS3', 'numeric_value' => 706],
        ] as $level) {
            DB::table('levels')->updateOrInsert(['name' => $level['name']], ['numeric_value' => $level['numeric_value'], 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * The institution-default (program_category/program_id/major_program_id
     * all null) PROCESS sequence (database/migrations/
     * 2026_09_14_000007_dynamic_admission_seed_process_types.php's own
     * SEED constant — the only place this codebase names every PROCESS
     * step's correct stage_type/config together) plus MAJOR_PROGRAM_CHOICE
     * (A16) ahead of it, and the FORM group's 8-step default shape
     * (database/migrations/2026_08_25_000012_seed_admission_step_definitions.php).
     */
    private function seedAdmissionSteps($now): void
    {
        foreach ([
            ['key' => 'major_program_choice', 'order' => 1, 'label' => 'Choose Your Major Program', 'type' => 'MAJOR_PROGRAM_CHOICE', 'config' => []],
            ['key' => 'CHOICE_PROGRAM', 'order' => 2, 'label' => 'Program Choice', 'type' => 'PROGRAM_CHOICE', 'config' => ['collectEntryMode' => true, 'collectStudyMode' => true, 'collectStartTerm' => true]],
            ['key' => 'APPLICATION_PAYMENT', 'order' => 3, 'label' => 'Application Payment', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'APPLICATION', 'allowInstallments' => false]],
            ['key' => 'APPLICATION_FORM', 'order' => 4, 'label' => 'Application Form', 'type' => 'FORM', 'config' => []],
            ['key' => 'ADMISSION_STATUS', 'order' => 5, 'label' => 'Admission Status', 'type' => 'DECISION', 'config' => ['showOfferExpiry' => true]],
            ['key' => 'ACCEPTANCE_FEE', 'order' => 6, 'label' => 'Acceptance Fee', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'ACCEPTANCE', 'allowInstallments' => false]],
            ['key' => 'TUITION_PAYMENT', 'order' => 7, 'label' => 'Tuition Payment', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'TUITION', 'allowInstallments' => true, 'minimumPercent' => 50]],
            ['key' => 'COMPLETED', 'order' => 8, 'label' => 'Complete', 'type' => 'COMPLETE', 'config' => ['message' => 'Your admission is complete.', 'ctaLabel' => 'Go to my courses', 'ctaHref' => '/student/courses']],
        ] as $step) {
            DB::table('admission_step_definitions')->updateOrInsert(
                ['group' => 'PROCESS', 'step_key' => $step['key'], 'program_category' => null, 'program_id' => null, 'major_program_id' => null],
                ['step_order' => $step['order'], 'label' => $step['label'], 'description' => null, 'is_required' => true, 'is_active' => true, 'stage_type' => $step['type'], 'config' => json_encode($step['config']), 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // Current keys (PERSONAL_INFO...), not the old lowercase ones this
        // used to write: the system-field catalogue and the frontend expect
        // the current keys (fixed 2026-11-19).
        StandardAdmissionForm::normaliseLegacyStepKeys();
        foreach (StandardAdmissionForm::steps() as $step) {
            DB::table('admission_step_definitions')->updateOrInsert(
                ['group' => 'FORM', 'step_key' => $step['key'], 'program_category' => null, 'program_id' => null, 'major_program_id' => null],
                ['step_order' => $step['order'], 'label' => $step['label'], 'description' => $step['description'], 'icon' => $step['icon'], 'is_required' => $step['required'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    private function resetFeatureFlags($now): void
    {
        // feature_registry.key is the feature code; feature_flags.feature
        // stores that same code (FeatureRegistrySeeder's own convention).
        $registry = DB::table('feature_registry')->get(['key', 'default_enabled']);
        foreach ($registry as $r) {
            DB::table('feature_flags')->updateOrInsert(
                ['feature' => $r->key],
                ['enabled' => (bool) $r->default_enabled, 'updated_by' => null, 'updated_at' => $now]
            );
        }
        // A flag for a feature no longer in the registry is meaningless - drop it.
        DB::table('feature_flags')->whereNotIn('feature', $registry->pluck('key'))->delete();
    }

    /**
     * SCHEMA_CHANGES.md §3 — rows kept, values reset. No default-value
     * catalogue exists anywhere in this codebase yet (TABLE_AUDIT.md Q3),
     * so this resets only what's safely universal: every secret value
     * (credential fields, by key-name convention — see
     * GatewayProviderCatalog::isSecretField() for the equivalent
     * convention this codebase already uses elsewhere) goes to NULL; a
     * small set of known non-secret keys get an explicit default;
     * anything else keeps its current value untouched rather than guess
     * at a default that doesn't exist.
     */
    private function resetSettings($now): void
    {
        $knownDefaults = [
            'university_name' => 'New Institution',
            'active_gateway' => 'credo',
        ];

        $secretKeyNeedles = ['secret', 'token', 'password', 'api_key'];

        $rows = DB::table('settings')->get(['id', 'key', 'group', 'value']);
        foreach ($rows as $row) {
            if (array_key_exists($row->key, $knownDefaults)) {
                DB::table('settings')->where('id', $row->id)->update(['value' => $knownDefaults[$row->key], 'updated_at' => $now]);

                continue;
            }

            $isSecret = false;
            foreach ($secretKeyNeedles as $needle) {
                if (str_contains(strtolower($row->key), $needle)) {
                    $isSecret = true;

                    break;
                }
            }
            if ($isSecret) {
                DB::table('settings')->where('id', $row->id)->update(['value' => null, 'updated_at' => $now]);
            }
        }

        if (! DB::table('settings')->where('key', 'university_name')->exists()) {
            DB::table('settings')->insert(['key' => 'university_name', 'group' => 'university', 'value' => 'New Institution', 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
