<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic Admission, README.md §5 step 2 / SCHEMA_CHANGES.md §6 — seeds
 * AdmissionFormField rows for the 8 existing FORM steps, matching
 * exactly what CreateApplicationRequest/ApplicationService already ask
 * for and store today (same systemKey -> column mapping as
 * SystemFieldCatalog) — this only gives the admin a way to reshape the
 * form going forward, it doesn't change what today's submission produces.
 */
return new class extends Migration
{
    public function up(): void
    {
        $stepIds = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->whereNull('program_category')->whereNull('program_id')
            ->pluck('id', 'step_key');

        $now = now();
        $rows = [];

        $add = function (string $stepKey, array $field) use (&$rows, $stepIds, $now) {
            if (! isset($stepIds[$stepKey])) {
                return;
            }
            $rows[] = array_merge([
                'admission_step_definition_id' => $stepIds[$stepKey],
                'is_required' => false,
                'is_active' => true,
                'locked_required' => false,
                'width' => 'FULL',
                'repeatable' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ], $field);
        };

        $bool = fn($field, $op) => json_encode(['field' => $field, 'op' => $op]);

        // PERSONAL_INFO
        $add('PERSONAL_INFO', ['key' => 'nationality', 'label' => 'Nationality', 'type' => 'SELECT', 'order' => 1, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nationality', 'options_source' => 'COUNTRIES']);
        $add('PERSONAL_INFO', ['key' => 'state_of_origin', 'label' => 'State of Origin', 'type' => 'SELECT', 'order' => 2, 'is_required' => true, 'locked_required' => true, 'system_key' => 'stateOfOrigin', 'options_source' => 'STATES', 'depends_on' => 'nationality']);
        $add('PERSONAL_INFO', ['key' => 'lga', 'label' => 'LGA', 'type' => 'SELECT', 'order' => 3, 'is_required' => true, 'locked_required' => true, 'system_key' => 'lga', 'options_source' => 'LGAS', 'depends_on' => 'state_of_origin']);
        $add('PERSONAL_INFO', ['key' => 'religion', 'label' => 'Religion', 'type' => 'SELECT', 'order' => 4, 'is_required' => true, 'locked_required' => true, 'system_key' => 'religion', 'options' => json_encode([['value' => 'Christianity', 'label' => 'Christianity'], ['value' => 'Islam', 'label' => 'Islam'], ['value' => 'Traditional', 'label' => 'Traditional'], ['value' => 'Other', 'label' => 'Other']])]);
        $add('PERSONAL_INFO', ['key' => 'dob', 'label' => 'Date of Birth', 'type' => 'DATE', 'order' => 5, 'is_required' => true, 'locked_required' => true, 'system_key' => 'dob']);
        $add('PERSONAL_INFO', ['key' => 'gender', 'label' => 'Gender', 'type' => 'RADIO', 'order' => 6, 'is_required' => true, 'locked_required' => true, 'system_key' => 'gender', 'options' => json_encode([['value' => 'MALE', 'label' => 'Male'], ['value' => 'FEMALE', 'label' => 'Female']])]);
        $add('PERSONAL_INFO', ['key' => 'hometown', 'label' => 'Hometown', 'type' => 'TEXT', 'order' => 7, 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometown']);
        $add('PERSONAL_INFO', ['key' => 'hometown_address', 'label' => 'Hometown Address', 'type' => 'TEXTAREA', 'order' => 8, 'is_required' => true, 'locked_required' => true, 'system_key' => 'hometownAddress', 'validation' => json_encode(['minLength' => 10])]);
        $add('PERSONAL_INFO', ['key' => 'contact_address', 'label' => 'Contact Address', 'type' => 'TEXTAREA', 'order' => 9, 'is_required' => true, 'locked_required' => true, 'system_key' => 'contactAddress', 'validation' => json_encode(['minLength' => 10])]);
        $add('PERSONAL_INFO', ['key' => 'has_disability', 'label' => 'Do you have a disability?', 'type' => 'BOOLEAN', 'order' => 10, 'system_key' => 'hasDisability']);
        $add('PERSONAL_INFO', ['key' => 'disability', 'label' => 'Please describe', 'type' => 'TEXT', 'order' => 11, 'system_key' => 'disability', 'visible_when' => $bool('has_disability', 'isTrue')]);

        // SPONSOR_INFO
        $add('SPONSOR_INFO', ['key' => 'has_sponsor', 'label' => 'Do you have a sponsor?', 'type' => 'BOOLEAN', 'order' => 1, 'system_key' => 'hasSponsor']);
        $add('SPONSOR_INFO', ['key' => 'sponsor_name', 'label' => "Sponsor's Name", 'type' => 'TEXT', 'order' => 2, 'is_required' => true, 'system_key' => 'sponsorName', 'visible_when' => $bool('has_sponsor', 'isTrue')]);
        $add('SPONSOR_INFO', ['key' => 'sponsor_relationship', 'label' => 'Relationship', 'type' => 'SELECT', 'order' => 3, 'is_required' => true, 'system_key' => 'sponsorRelationship', 'options' => json_encode([['value' => 'Parent', 'label' => 'Parent'], ['value' => 'Sibling', 'label' => 'Sibling'], ['value' => 'Spouse', 'label' => 'Spouse'], ['value' => 'Guardian', 'label' => 'Guardian'], ['value' => 'Other', 'label' => 'Other']]), 'visible_when' => $bool('has_sponsor', 'isTrue')]);
        $add('SPONSOR_INFO', ['key' => 'sponsor_email', 'label' => "Sponsor's Email", 'type' => 'EMAIL', 'order' => 4, 'is_required' => true, 'system_key' => 'sponsorEmail', 'visible_when' => $bool('has_sponsor', 'isTrue')]);
        $add('SPONSOR_INFO', ['key' => 'sponsor_contact_address', 'label' => "Sponsor's Address", 'type' => 'TEXTAREA', 'order' => 5, 'is_required' => true, 'system_key' => 'sponsorContactAddress', 'validation' => json_encode(['minLength' => 10]), 'visible_when' => $bool('has_sponsor', 'isTrue')]);
        $add('SPONSOR_INFO', ['key' => 'sponsor_phone_number', 'label' => "Sponsor's Phone", 'type' => 'PHONE', 'order' => 6, 'is_required' => true, 'system_key' => 'sponsorPhoneNumber', 'validation' => json_encode(['minLength' => 10]), 'visible_when' => $bool('has_sponsor', 'isTrue')]);

        // NEXT_OF_KIN
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_name', 'label' => 'Full Name', 'type' => 'TEXT', 'order' => 1, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinName']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_relationship', 'label' => 'Relationship', 'type' => 'SELECT', 'order' => 2, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinRelationship', 'options' => json_encode(array_map(fn($v) => ['value' => $v, 'label' => $v], ['Parent', 'Sibling', 'Spouse', 'Guardian', 'Uncle', 'Aunt', 'Other']))]);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_phone_number', 'label' => 'Phone Number', 'type' => 'PHONE', 'order' => 3, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinPhoneNumber']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_address', 'label' => 'Address', 'type' => 'TEXTAREA', 'order' => 4, 'is_required' => true, 'locked_required' => true, 'system_key' => 'nextOfKinAddress']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_email', 'label' => 'Email', 'type' => 'EMAIL', 'order' => 5, 'system_key' => 'nextOfKinEmail']);
        $add('NEXT_OF_KIN', ['key' => 'is_next_of_kin_primary_contact', 'label' => 'Primary contact?', 'type' => 'BOOLEAN', 'order' => 6, 'system_key' => 'isNextOfKinPrimaryContact']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_alternate_phone_number', 'label' => 'Alternate Phone', 'type' => 'PHONE', 'order' => 7, 'system_key' => 'nextOfKinAlternatePhoneNumber']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_occupation', 'label' => 'Occupation', 'type' => 'TEXT', 'order' => 8, 'system_key' => 'nextOfKinOccupation']);
        $add('NEXT_OF_KIN', ['key' => 'next_of_kin_workplace', 'label' => 'Workplace', 'type' => 'TEXT', 'order' => 9, 'system_key' => 'nextOfKinWorkplace']);

        // DOCUMENTS
        $add('DOCUMENTS', ['key' => 'passport', 'label' => 'Passport Photograph', 'type' => 'FILE', 'order' => 1, 'is_required' => true, 'locked_required' => true, 'system_key' => 'passport', 'validation' => json_encode(['accept' => 'IMAGE', 'maxSizeMb' => 5])]);
        $add('DOCUMENTS', ['key' => 'first_school_leaving', 'label' => 'First School Leaving Certificate', 'type' => 'FILE', 'order' => 2, 'system_key' => 'firstSchoolLeaving', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5])]);
        $add('DOCUMENTS', ['key' => 'o_level', 'label' => 'O-Level Result', 'type' => 'FILE', 'order' => 3, 'system_key' => 'oLevel', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5])]);
        $add('DOCUMENTS', ['key' => 'other_documents', 'label' => 'Other Documents', 'type' => 'FILE', 'order' => 4, 'system_key' => 'otherDocuments', 'repeatable' => true, 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5, 'multiple' => true, 'maxItems' => 5])]);

        // QUALIFICATION_FIELDS
        $add('QUALIFICATION_FIELDS', ['key' => 'awaiting_result', 'label' => 'Awaiting Result?', 'type' => 'BOOLEAN', 'order' => 1, 'system_key' => 'awaitingResult']);
        $add('QUALIFICATION_FIELDS', ['key' => 'combined_result', 'label' => 'Result Type', 'type' => 'RADIO', 'order' => 2, 'is_required' => true, 'system_key' => 'combinedResult', 'options' => json_encode([['value' => 'single_result', 'label' => 'Single Sitting'], ['value' => 'combined_result', 'label' => 'Combined Sittings']]), 'visible_when' => $bool('awaiting_result', 'isFalse')]);

        // EXAM_SITTING
        $add('EXAM_SITTING', ['key' => 'first_sitting_type', 'label' => 'First Sitting Exam Type', 'type' => 'SELECT', 'order' => 1, 'is_required' => true, 'system_key' => 'firstSittingType', 'options_source' => 'EXAM_TYPES', 'visible_when' => $bool('awaiting_result', 'isFalse')]);
        $add('EXAM_SITTING', ['key' => 'first_sitting_year', 'label' => 'First Sitting Year', 'type' => 'YEAR', 'order' => 2, 'is_required' => true, 'system_key' => 'firstSittingYear', 'visible_when' => $bool('awaiting_result', 'isFalse')]);
        $add('EXAM_SITTING', ['key' => 'first_sitting_exam_number', 'label' => 'First Sitting Exam Number', 'type' => 'TEXT', 'order' => 3, 'is_required' => true, 'system_key' => 'firstSittingExamNumber', 'visible_when' => $bool('awaiting_result', 'isFalse')]);
        $add('EXAM_SITTING', ['key' => 'second_sitting_type', 'label' => 'Second Sitting Exam Type', 'type' => 'SELECT', 'order' => 4, 'is_required' => true, 'system_key' => 'secondSittingType', 'options_source' => 'EXAM_TYPES', 'visible_when' => json_encode(['all' => [['field' => 'awaiting_result', 'op' => 'isFalse'], ['field' => 'combined_result', 'op' => 'equals', 'value' => 'combined_result']]])]);
        $add('EXAM_SITTING', ['key' => 'second_sitting_year', 'label' => 'Second Sitting Year', 'type' => 'YEAR', 'order' => 5, 'is_required' => true, 'system_key' => 'secondSittingYear', 'visible_when' => json_encode(['all' => [['field' => 'awaiting_result', 'op' => 'isFalse'], ['field' => 'combined_result', 'op' => 'equals', 'value' => 'combined_result']]])]);
        $add('EXAM_SITTING', ['key' => 'second_sitting_exam_number', 'label' => 'Second Sitting Exam Number', 'type' => 'TEXT', 'order' => 6, 'is_required' => true, 'system_key' => 'secondSittingExamNumber', 'visible_when' => json_encode(['all' => [['field' => 'awaiting_result', 'op' => 'isFalse'], ['field' => 'combined_result', 'op' => 'equals', 'value' => 'combined_result']]])]);

        // QUALIFICATION_DOCUMENTS
        $add('QUALIFICATION_DOCUMENTS', ['key' => 'first_sitting_result', 'label' => 'First Sitting Result', 'type' => 'FILE', 'order' => 1, 'is_required' => true, 'system_key' => 'firstSittingResult', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5]), 'visible_when' => $bool('awaiting_result', 'isFalse')]);
        $add('QUALIFICATION_DOCUMENTS', ['key' => 'second_sitting_result', 'label' => 'Second Sitting Result', 'type' => 'FILE', 'order' => 2, 'is_required' => true, 'system_key' => 'secondSittingResult', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5]), 'visible_when' => json_encode(['all' => [['field' => 'awaiting_result', 'op' => 'isFalse'], ['field' => 'combined_result', 'op' => 'equals', 'value' => 'combined_result']]])]);

        // PROGRAM_SELECTION — README §6: only seeded/active when the
        // resolved process has NO PROGRAM_CHOICE stage. This app's
        // institution-wide process DOES have one (CHOICE_PROGRAM,
        // seeded in the prior migration), so this step's fields are
        // seeded but inactive — kept for a future process that omits
        // PROGRAM_CHOICE, e.g. a program-scoped override.
        $add('PROGRAM_SELECTION', ['key' => 'program_id', 'label' => 'Program', 'type' => 'SELECT', 'order' => 1, 'is_required' => true, 'is_active' => false, 'system_key' => null, 'options_source' => 'PROGRAMS']);
        $add('PROGRAM_SELECTION', ['key' => 'entry_mode', 'label' => 'Entry Mode', 'type' => 'SELECT', 'order' => 2, 'is_required' => true, 'is_active' => false, 'options_source' => 'ENTRY_MODES']);
        $add('PROGRAM_SELECTION', ['key' => 'start_term', 'label' => 'Start Term', 'type' => 'TEXT', 'order' => 3, 'is_required' => true, 'is_active' => false]);
        $add('PROGRAM_SELECTION', ['key' => 'study_mode', 'label' => 'Study Mode', 'type' => 'RADIO', 'order' => 4, 'is_required' => true, 'is_active' => false, 'options' => json_encode([['value' => 'online', 'label' => 'Online'], ['value' => 'offline', 'label' => 'Offline']])]);

        foreach ($rows as $row) {
            DB::table('admission_form_fields')->insert($row);
        }
    }

    public function down(): void
    {
        $stepIds = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->whereNull('program_category')->whereNull('program_id')
            ->pluck('id');

        DB::table('admission_form_fields')->whereIn('admission_step_definition_id', $stepIds)->delete();
    }
};
