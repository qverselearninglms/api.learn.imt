<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every major program's application form gets the Personal Information step
 * (2026-11-18), as Polynek has it: the institution-default PERSONAL_INFO step
 * and its questions (nationality, state, LGA, religion, date of birth,
 * gender, hometown, hometown and contact address, disability - seeded by
 * 2026_09_14_000008, same in both codebases) are copied onto each major
 * program whose own form left it out. The server requires these fields, so
 * applicants on those forms were rejected for questions they never saw.
 *
 * - no PERSONAL_INFO row for the major program -> the step and its fields are copied;
 * - a row that is switched off -> switched on;
 * - a row missing some of the standard questions -> the missing ones are added.
 * Nothing an admin already configured is changed or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $bool = fn($field, $op) => json_encode(['field' => $field, 'op' => $op]);
        // The standard questions, exactly as seeded by 2026_09_14_000008 (Polynek has the same).
        $standard = [
            ['key' => 'nationality', 'label' => 'Nationality', 'type' => 'SELECT', 'order' => 1, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nationality', 'options_source' => 'COUNTRIES'],
            ['key' => 'state_of_origin', 'label' => 'State of Origin', 'type' => 'SELECT', 'order' => 2, 'is_required' => true, 'locked_required' => true, 'system_key' => 'stateOfOrigin', 'options_source' => 'STATES', 'depends_on' => 'nationality'],
            ['key' => 'lga', 'label' => 'LGA', 'type' => 'SELECT', 'order' => 3, 'is_required' => true, 'locked_required' => true, 'system_key' => 'lga', 'options_source' => 'LGAS', 'depends_on' => 'state_of_origin'],
            ['key' => 'religion', 'label' => 'Religion', 'type' => 'SELECT', 'order' => 4, 'is_required' => true, 'locked_required' => true, 'system_key' => 'religion', 'options' => json_encode([['value' => 'Christianity', 'label' => 'Christianity'], ['value' => 'Islam', 'label' => 'Islam'], ['value' => 'Traditional', 'label' => 'Traditional'], ['value' => 'Other', 'label' => 'Other']])],
            ['key' => 'dob', 'label' => 'Date of Birth', 'type' => 'DATE', 'order' => 5, 'is_required' => true, 'locked_required' => true, 'system_key' => 'dob'],
            ['key' => 'gender', 'label' => 'Gender', 'type' => 'RADIO', 'order' => 6, 'is_required' => true, 'locked_required' => true, 'system_key' => 'gender', 'options' => json_encode([['value' => 'MALE', 'label' => 'Male'], ['value' => 'FEMALE', 'label' => 'Female']])],
            ['key' => 'hometown', 'label' => 'Hometown', 'type' => 'TEXT', 'order' => 7, 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometown'],
            ['key' => 'hometown_address', 'label' => 'Hometown Address', 'type' => 'TEXTAREA', 'order' => 8, 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometownAddress', 'validation' => json_encode(['minLength' => 10])],
            ['key' => 'contact_address', 'label' => 'Contact Address', 'type' => 'TEXTAREA', 'order' => 9, 'is_required' => true, 'locked_required' => true, 'system_key' => 'contactAddress', 'validation' => json_encode(['minLength' => 10])],
            ['key' => 'has_disability', 'label' => 'Do you have a disability?', 'type' => 'BOOLEAN', 'order' => 10, 'system_key' => 'hasDisability'],
            ['key' => 'disability', 'label' => 'Please describe', 'type' => 'TEXT', 'order' => 11, 'system_key' => 'disability', 'visible_when' => $bool('has_disability', 'isTrue')],
        ];
        $defaultFields = collect($standard)->map(fn(array $f) => (object) array_merge([
            'is_required' => false, 'is_active' => true, 'locked_required' => false,
            'width' => 'FULL', 'repeatable' => false, 'system_key' => null,
        ], $f));
        // The institution's own default step (label, description, icon), or the standard one.
        $default = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->where('step_key', 'PERSONAL_INFO')
            ->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id')
            ->first();
        $stepRow = [
            'group' => 'FORM', 'step_key' => 'PERSONAL_INFO',
            'label' => $default->label ?? 'Personal Information',
            'description' => $default->description ?? 'Your personal details',
            'icon' => $default->icon ?? 'User',
            'is_required' => true,
        ];

        $majorPrograms = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->whereNotNull('major_program_id')->whereNull('program_id')
            ->distinct()->pluck('major_program_id');

        $now = now();
        foreach ($majorPrograms as $majorProgramId) {
            $step = DB::table('admission_step_definitions')
                ->where('group', 'FORM')->where('step_key', 'PERSONAL_INFO')
                ->where('major_program_id', $majorProgramId)->whereNull('program_id')
                ->first();

            if ($step === null) {
                $first = (int) DB::table('admission_step_definitions')
                    ->where('group', 'FORM')->where('major_program_id', $majorProgramId)->whereNull('program_id')
                    ->min('step_order');
                $row = $stepRow;
                $row['major_program_id'] = $majorProgramId;
                $row['step_order'] = $first - 1; // first on the form
                $row['is_active'] = true;
                $row['created_at'] = $now;
                $row['updated_at'] = $now;
                $stepId = DB::table('admission_step_definitions')->insertGetId($row);
            } else {
                $stepId = $step->id;
                if (! $step->is_active) {
                    DB::table('admission_step_definitions')->where('id', $stepId)->update(['is_active' => true, 'updated_at' => $now]);
                }
            }

            $haveKeys = DB::table('admission_form_fields')->where('admission_step_definition_id', $stepId)->pluck('key')->all();
            $haveSystem = DB::table('admission_form_fields')->where('admission_step_definition_id', $stepId)->whereNotNull('system_key')->pluck('system_key')->all();
            foreach ($defaultFields as $f) {
                if (in_array($f->key, $haveKeys, true) || ($f->system_key !== null && in_array($f->system_key, $haveSystem, true))) {
                    continue;
                }
                $field = (array) $f;
                $field['admission_step_definition_id'] = $stepId;
                $field['created_at'] = $now;
                $field['updated_at'] = $now;
                DB::table('admission_form_fields')->insert($field);
            }
        }
    }

    public function down(): void
    {
    }
};
