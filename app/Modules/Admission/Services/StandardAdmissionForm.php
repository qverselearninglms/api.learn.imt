<?php

namespace App\Modules\Admission\Services;

use Illuminate\Support\Facades\DB;

/**
 * The standard application form: the FORM steps every institution starts
 * with and the questions each one asks. The questions are the same set as
 * database/migrations/2026_09_14_000008_dynamic_admission_seed_form_fields.php,
 * which Polynek and ESUT share. The step keys, icons and required flags
 * match 2026_08_26_000002_realign_admission_step_definitions_to_group_registry.php.
 *
 * Two places use this class:
 * - InstanceDefaultsSeeder, so an instance reset gives the form back its
 *   steps and questions. Before 2026-11-19 a reset re-created the steps
 *   under their old lowercase keys (personal_information...) and left
 *   every step with no questions.
 * - 2026_11_19_000001_restore_standard_admission_form_questions, which
 *   repairs instances that were already reset.
 *
 * Questions are only added to a step that has none at all. A step where an
 * admin has added, removed or edited questions is never changed.
 */
class StandardAdmissionForm
{
    /** Old step keys (2026_08_25_000012) -> current keys. */
    public const LEGACY_STEP_KEYS = [
        'personal_information' => 'PERSONAL_INFO',
        'sponsor_information' => 'SPONSOR_INFO',
        'next_of_kin' => 'NEXT_OF_KIN',
        'documents' => 'DOCUMENTS',
        'qualification_fields' => 'QUALIFICATION_FIELDS',
        'exam_sitting' => 'EXAM_SITTING',
        'qualification_documents' => 'QUALIFICATION_DOCUMENTS',
        'program_selection' => 'PROGRAM_SELECTION',
    ];

    /** @return list<array{key: string, order: int, label: string, description: string, icon: string, required: bool}> */
    public static function steps(): array
    {
        return [
            ['key' => 'PERSONAL_INFO', 'order' => 1, 'label' => 'Personal Information', 'description' => 'LGA, religion, date of birth, gender, hometown, addresses, disability.', 'icon' => 'User', 'required' => true],
            ['key' => 'SPONSOR_INFO', 'order' => 2, 'label' => 'Sponsor Information', 'description' => 'Conditional sponsor details, shown only when the applicant indicates they have a sponsor.', 'icon' => 'Users', 'required' => false],
            ['key' => 'NEXT_OF_KIN', 'order' => 3, 'label' => 'Next of Kin', 'description' => 'Name, relationship, phone, address, email, occupation.', 'icon' => 'Contact', 'required' => true],
            ['key' => 'DOCUMENTS', 'order' => 4, 'label' => 'Documents', 'description' => 'Passport photo, first school leaving certificate, O-level result, other supporting documents.', 'icon' => 'Paperclip', 'required' => true],
            ['key' => 'QUALIFICATION_FIELDS', 'order' => 5, 'label' => 'Qualification Fields', 'description' => 'Combined result type, awaiting-result flag.', 'icon' => 'GraduationCap', 'required' => true],
            ['key' => 'EXAM_SITTING', 'order' => 6, 'label' => 'Exam Sitting', 'description' => 'First/second sitting exam type, year, exam number.', 'icon' => 'BookOpen', 'required' => false],
            ['key' => 'QUALIFICATION_DOCUMENTS', 'order' => 7, 'label' => 'Qualification Documents', 'description' => 'First and second sitting result documents.', 'icon' => 'FileCheck', 'required' => false],
            ['key' => 'PROGRAM_SELECTION', 'order' => 8, 'label' => 'Program Selection', 'description' => 'Start term, study mode, agreement to terms.', 'icon' => 'ListChecks', 'required' => true],
            ['key' => 'REVIEW', 'order' => 9, 'label' => 'Review', 'description' => 'Final review of all entered information before submission.', 'icon' => 'Eye', 'required' => true],
        ];
    }

    /**
     * The standard questions for each FORM step key, as admission_form_fields
     * column values (without the step id and timestamps).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function fields(): array
    {
        $bool = fn (string $field, string $op) => json_encode(['field' => $field, 'op' => $op]);
        $combined = json_encode(['all' => [['field' => 'awaiting_result', 'op' => 'isFalse'], ['field' => 'combined_result', 'op' => 'equals', 'value' => 'combined_result']]]);
        $opts = fn (array $values) => json_encode(array_map(fn ($v) => ['value' => $v, 'label' => $v], $values));
        $doc = json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5]);
        $min10 = json_encode(['minLength' => 10]);

        $sets = [
            'PERSONAL_INFO' => [
                ['key' => 'nationality', 'label' => 'Nationality', 'type' => 'SELECT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'nationality', 'options_source' => 'COUNTRIES'],
                ['key' => 'state_of_origin', 'label' => 'State of Origin', 'type' => 'SELECT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'stateOfOrigin', 'options_source' => 'STATES', 'depends_on' => 'nationality'],
                ['key' => 'lga', 'label' => 'LGA', 'type' => 'SELECT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'lga', 'options_source' => 'LGAS', 'depends_on' => 'state_of_origin'],
                ['key' => 'religion', 'label' => 'Religion', 'type' => 'SELECT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'religion', 'options' => $opts(['Christianity', 'Islam', 'Traditional', 'Other'])],
                ['key' => 'dob', 'label' => 'Date of Birth', 'type' => 'DATE', 'is_required' => true, 'locked_required' => true, 'system_key' => 'dob'],
                ['key' => 'gender', 'label' => 'Gender', 'type' => 'RADIO', 'is_required' => true, 'locked_required' => true, 'system_key' => 'gender', 'options' => json_encode([['value' => 'MALE', 'label' => 'Male'], ['value' => 'FEMALE', 'label' => 'Female']])],
                ['key' => 'hometown', 'label' => 'Hometown', 'type' => 'TEXT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometown'],
                ['key' => 'hometown_address', 'label' => 'Hometown Address', 'type' => 'TEXTAREA', 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometownAddress', 'validation' => $min10],
                ['key' => 'contact_address', 'label' => 'Contact Address', 'type' => 'TEXTAREA', 'is_required' => true, 'locked_required' => true, 'system_key' => 'contactAddress', 'validation' => $min10],
                ['key' => 'has_disability', 'label' => 'Do you have a disability?', 'type' => 'BOOLEAN', 'system_key' => 'hasDisability'],
                ['key' => 'disability', 'label' => 'Please describe', 'type' => 'TEXT', 'system_key' => 'disability', 'visible_when' => $bool('has_disability', 'isTrue')],
            ],
            'SPONSOR_INFO' => [
                ['key' => 'has_sponsor', 'label' => 'Do you have a sponsor?', 'type' => 'BOOLEAN', 'system_key' => 'hasSponsor'],
                ['key' => 'sponsor_name', 'label' => "Sponsor's Name", 'type' => 'TEXT', 'is_required' => true, 'system_key' => 'sponsorName', 'visible_when' => $bool('has_sponsor', 'isTrue')],
                ['key' => 'sponsor_relationship', 'label' => 'Relationship', 'type' => 'SELECT', 'is_required' => true, 'system_key' => 'sponsorRelationship', 'options' => $opts(['Parent', 'Sibling', 'Spouse', 'Guardian', 'Other']), 'visible_when' => $bool('has_sponsor', 'isTrue')],
                ['key' => 'sponsor_email', 'label' => "Sponsor's Email", 'type' => 'EMAIL', 'is_required' => true, 'system_key' => 'sponsorEmail', 'visible_when' => $bool('has_sponsor', 'isTrue')],
                ['key' => 'sponsor_contact_address', 'label' => "Sponsor's Address", 'type' => 'TEXTAREA', 'is_required' => true, 'system_key' => 'sponsorContactAddress', 'validation' => $min10, 'visible_when' => $bool('has_sponsor', 'isTrue')],
                ['key' => 'sponsor_phone_number', 'label' => "Sponsor's Phone", 'type' => 'PHONE', 'is_required' => true, 'system_key' => 'sponsorPhoneNumber', 'validation' => $min10, 'visible_when' => $bool('has_sponsor', 'isTrue')],
            ],
            'NEXT_OF_KIN' => [
                ['key' => 'next_of_kin_name', 'label' => 'Full Name', 'type' => 'TEXT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinName'],
                ['key' => 'next_of_kin_relationship', 'label' => 'Relationship', 'type' => 'SELECT', 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinRelationship', 'options' => $opts(['Parent', 'Sibling', 'Spouse', 'Guardian', 'Uncle', 'Aunt', 'Other'])],
                ['key' => 'next_of_kin_phone_number', 'label' => 'Phone Number', 'type' => 'PHONE', 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinPhoneNumber'],
                ['key' => 'next_of_kin_address', 'label' => 'Address', 'type' => 'TEXTAREA', 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinAddress'],
                ['key' => 'next_of_kin_email', 'label' => 'Email', 'type' => 'EMAIL', 'system_key' => 'nextOfKinEmail'],
                ['key' => 'is_next_of_kin_primary_contact', 'label' => 'Primary contact?', 'type' => 'BOOLEAN', 'system_key' => 'isNextOfKinPrimaryContact'],
                ['key' => 'next_of_kin_alternate_phone_number', 'label' => 'Alternate Phone', 'type' => 'PHONE', 'system_key' => 'nextOfKinAlternatePhoneNumber'],
                ['key' => 'next_of_kin_occupation', 'label' => 'Occupation', 'type' => 'TEXT', 'system_key' => 'nextOfKinOccupation'],
                ['key' => 'next_of_kin_workplace', 'label' => 'Workplace', 'type' => 'TEXT', 'system_key' => 'nextOfKinWorkplace'],
            ],
            'DOCUMENTS' => [
                ['key' => 'passport', 'label' => 'Passport Photograph', 'type' => 'FILE', 'is_required' => true, 'locked_required' => true, 'system_key' => 'passport', 'validation' => json_encode(['accept' => 'IMAGE', 'maxSizeMb' => 5])],
                ['key' => 'first_school_leaving', 'label' => 'First School Leaving Certificate', 'type' => 'FILE', 'system_key' => 'firstSchoolLeaving', 'validation' => $doc],
                ['key' => 'o_level', 'label' => 'O-Level Result', 'type' => 'FILE', 'system_key' => 'oLevel', 'validation' => $doc],
                ['key' => 'other_documents', 'label' => 'Other Documents', 'type' => 'FILE', 'system_key' => 'otherDocuments', 'repeatable' => true, 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5, 'multiple' => true, 'maxItems' => 5])],
            ],
            'QUALIFICATION_FIELDS' => [
                ['key' => 'awaiting_result', 'label' => 'Awaiting Result?', 'type' => 'BOOLEAN', 'system_key' => 'awaitingResult'],
                ['key' => 'combined_result', 'label' => 'Result Type', 'type' => 'RADIO', 'is_required' => true, 'system_key' => 'combinedResult', 'options' => json_encode([['value' => 'single_result', 'label' => 'Single Sitting'], ['value' => 'combined_result', 'label' => 'Combined Sittings']]), 'visible_when' => $bool('awaiting_result', 'isFalse')],
            ],
            'EXAM_SITTING' => [
                ['key' => 'first_sitting_type', 'label' => 'First Sitting Exam Type', 'type' => 'SELECT', 'is_required' => true, 'system_key' => 'firstSittingType', 'options_source' => 'EXAM_TYPES', 'visible_when' => $bool('awaiting_result', 'isFalse')],
                ['key' => 'first_sitting_year', 'label' => 'First Sitting Year', 'type' => 'YEAR', 'is_required' => true, 'system_key' => 'firstSittingYear', 'visible_when' => $bool('awaiting_result', 'isFalse')],
                ['key' => 'first_sitting_exam_number', 'label' => 'First Sitting Exam Number', 'type' => 'TEXT', 'is_required' => true, 'system_key' => 'firstSittingExamNumber', 'visible_when' => $bool('awaiting_result', 'isFalse')],
                ['key' => 'second_sitting_type', 'label' => 'Second Sitting Exam Type', 'type' => 'SELECT', 'is_required' => true, 'system_key' => 'secondSittingType', 'options_source' => 'EXAM_TYPES', 'visible_when' => $combined],
                ['key' => 'second_sitting_year', 'label' => 'Second Sitting Year', 'type' => 'YEAR', 'is_required' => true, 'system_key' => 'secondSittingYear', 'visible_when' => $combined],
                ['key' => 'second_sitting_exam_number', 'label' => 'Second Sitting Exam Number', 'type' => 'TEXT', 'is_required' => true, 'system_key' => 'secondSittingExamNumber', 'visible_when' => $combined],
            ],
            'QUALIFICATION_DOCUMENTS' => [
                ['key' => 'first_sitting_result', 'label' => 'First Sitting Result', 'type' => 'FILE', 'is_required' => true, 'system_key' => 'firstSittingResult', 'validation' => $doc, 'visible_when' => $bool('awaiting_result', 'isFalse')],
                ['key' => 'second_sitting_result', 'label' => 'Second Sitting Result', 'type' => 'FILE', 'is_required' => true, 'system_key' => 'secondSittingResult', 'validation' => $doc, 'visible_when' => $combined],
            ],
            // Inactive by default: the PROGRAM_CHOICE stage asks these
            // (see 2026_09_14_000008's note on PROGRAM_SELECTION).
            'PROGRAM_SELECTION' => [
                ['key' => 'program_id', 'label' => 'Program', 'type' => 'SELECT', 'is_required' => true, 'is_active' => false, 'options_source' => 'PROGRAMS'],
                ['key' => 'entry_mode', 'label' => 'Entry Mode', 'type' => 'SELECT', 'is_required' => true, 'is_active' => false, 'options_source' => 'ENTRY_MODES'],
                ['key' => 'start_term', 'label' => 'Start Term', 'type' => 'TEXT', 'is_required' => true, 'is_active' => false],
                ['key' => 'study_mode', 'label' => 'Study Mode', 'type' => 'RADIO', 'is_required' => true, 'is_active' => false, 'options' => json_encode([['value' => 'online', 'label' => 'Online'], ['value' => 'offline', 'label' => 'Offline']])],
            ],
        ];

        foreach ($sets as $stepKey => $fields) {
            foreach ($fields as $i => $field) {
                $sets[$stepKey][$i] = array_merge([
                    'order' => $i + 1,
                    'is_required' => false,
                    'is_active' => true,
                    'locked_required' => false,
                    'width' => 'FULL',
                    'repeatable' => false,
                    'system_key' => null,
                ], $field);
            }
        }

        return $sets;
    }

    /**
     * Renames FORM steps still under an old lowercase key, in every scope.
     * Where the same scope already has a step under the current key, the
     * old one is switched off instead (if it has no questions) so the
     * admin doesn't see the step twice.
     */
    public static function normaliseLegacyStepKeys(): void
    {
        $icons = array_column(self::steps(), 'icon', 'key');
        $required = array_column(self::steps(), 'required', 'key');
        $now = now();

        $legacy = DB::table('admission_step_definitions')
            ->where('group', 'FORM')
            ->whereIn('step_key', array_keys(self::LEGACY_STEP_KEYS))
            ->get();

        foreach ($legacy as $step) {
            // MySQL compares step_key case-insensitively, so the query above
            // also returns current keys like NEXT_OF_KIN and DOCUMENTS
            // (lowercase in the old set too). Only exact old keys are renamed.
            if (! array_key_exists($step->step_key, self::LEGACY_STEP_KEYS)) {
                continue;
            }
            $newKey = self::LEGACY_STEP_KEYS[$step->step_key];
            $current = DB::table('admission_step_definitions')
                ->where('group', 'FORM')->whereRaw('BINARY step_key = ?', [$newKey])
                ->where('id', '!=', $step->id)
                ->where('program_category', $step->program_category)
                ->where('program_id', $step->program_id)
                ->where('major_program_id', $step->major_program_id)
                ->exists();

            if (! $current) {
                DB::table('admission_step_definitions')->where('id', $step->id)->update([
                    'step_key' => $newKey,
                    'icon' => $step->icon ?? $icons[$newKey],
                    'is_required' => $required[$newKey],
                    'updated_at' => $now,
                ]);
            } elseif (! DB::table('admission_form_fields')->where('admission_step_definition_id', $step->id)->exists()) {
                DB::table('admission_step_definitions')->where('id', $step->id)->update(['is_active' => false, 'updated_at' => $now]);
            }
        }
    }

    /**
     * Gives every standard FORM step that has no questions at all its
     * standard questions, in every scope (institution default, programme
     * category, programme, major programme). Returns the number of
     * questions added.
     */
    public static function fillEmptySteps(): int
    {
        $sets = self::fields();
        $now = now();
        $added = 0;

        $empty = DB::table('admission_step_definitions as s')
            ->where('s.group', 'FORM')
            ->whereIn('s.step_key', array_keys($sets))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('admission_form_fields as f')
                ->whereColumn('f.admission_step_definition_id', 's.id'))
            ->get(['s.id', 's.step_key']);

        foreach ($empty as $step) {
            // Case-insensitive match above: skip old lowercase keys (a
            // switched-off duplicate left by normaliseLegacyStepKeys()).
            if (! array_key_exists($step->step_key, $sets)) {
                continue;
            }
            // One insert per row: the rows don't all set the same columns.
            foreach ($sets[$step->step_key] as $field) {
                DB::table('admission_form_fields')->insert(array_merge($field, [
                    'admission_step_definition_id' => $step->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
                $added++;
            }
        }

        return $added;
    }
}
