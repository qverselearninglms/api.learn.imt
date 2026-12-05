<?php

namespace App\Modules\Admission\Services;

/**
 * Dynamic Admission, SCHEMA_CHANGES.md §3. Not a table the admin edits —
 * a fixed backend constant (GET /admissions/config/system-fields exposes
 * it read-only). `column` is the real admission_applications column (or
 * "documents" for a file, or "programChoice" for the four fields the
 * PROGRAM_CHOICE stage owns) a bound field's answer maps onto — the same
 * columns ApplicationService::submit() already writes today, so seeding
 * these onto the existing steps changes nothing about what a submission
 * produces, only how admins can reshape the form asking for it.
 */
class SystemFieldCatalog
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            ['systemKey' => 'programId', 'type' => 'SELECT', 'optionsSource' => 'PROGRAMS', 'lockedRequired' => true, 'column' => 'programChoice', 'defaultStepKey' => 'CHOICE_PROGRAM'],
            ['systemKey' => 'entryMode', 'type' => 'SELECT', 'optionsSource' => 'ENTRY_MODES', 'lockedRequired' => true, 'column' => 'programChoice', 'defaultStepKey' => 'CHOICE_PROGRAM'],
            ['systemKey' => 'startTerm', 'type' => 'SELECT', 'lockedRequired' => true, 'column' => 'programChoice', 'defaultStepKey' => 'CHOICE_PROGRAM'],
            ['systemKey' => 'studyMode', 'type' => 'RADIO', 'lockedRequired' => true, 'column' => 'programChoice', 'defaultStepKey' => 'CHOICE_PROGRAM'],

            ['systemKey' => 'nationality', 'type' => 'SELECT', 'optionsSource' => 'COUNTRIES', 'lockedRequired' => true, 'column' => 'nationality', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'stateOfOrigin', 'type' => 'SELECT', 'optionsSource' => 'STATES', 'dependsOnSystemKey' => 'nationality', 'lockedRequired' => true, 'column' => 'state_of_origin', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'lga', 'type' => 'SELECT', 'optionsSource' => 'LGAS', 'dependsOnSystemKey' => 'stateOfOrigin', 'lockedRequired' => true, 'column' => 'lga_of_origin', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'religion', 'type' => 'SELECT', 'lockedRequired' => true, 'column' => 'religion', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'dob', 'type' => 'DATE', 'lockedRequired' => true, 'column' => 'date_of_birth', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'gender', 'type' => 'RADIO', 'lockedRequired' => true, 'column' => 'gender', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'hometown', 'type' => 'TEXT', 'lockedRequired' => true, 'column' => 'hometown', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'hometownAddress', 'type' => 'TEXTAREA', 'lockedRequired' => true, 'column' => 'hometown_address', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'contactAddress', 'type' => 'TEXTAREA', 'lockedRequired' => true, 'column' => 'contact_address', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'hasDisability', 'type' => 'BOOLEAN', 'lockedRequired' => false, 'column' => 'has_disability', 'defaultStepKey' => 'PERSONAL_INFO'],
            ['systemKey' => 'disability', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'disability', 'defaultStepKey' => 'PERSONAL_INFO'],

            ['systemKey' => 'hasSponsor', 'type' => 'BOOLEAN', 'lockedRequired' => false, 'column' => 'has_sponsor', 'defaultStepKey' => 'SPONSOR_INFO'],
            ['systemKey' => 'sponsorName', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'sponsor_name', 'defaultStepKey' => 'SPONSOR_INFO'],
            ['systemKey' => 'sponsorRelationship', 'type' => 'SELECT', 'lockedRequired' => false, 'column' => 'sponsor_relationship', 'defaultStepKey' => 'SPONSOR_INFO'],
            ['systemKey' => 'sponsorEmail', 'type' => 'EMAIL', 'lockedRequired' => false, 'column' => 'sponsor_email', 'defaultStepKey' => 'SPONSOR_INFO'],
            ['systemKey' => 'sponsorContactAddress', 'type' => 'TEXTAREA', 'lockedRequired' => false, 'column' => 'sponsor_contact_address', 'defaultStepKey' => 'SPONSOR_INFO'],
            ['systemKey' => 'sponsorPhoneNumber', 'type' => 'PHONE', 'lockedRequired' => false, 'column' => 'sponsor_phone_number', 'defaultStepKey' => 'SPONSOR_INFO'],

            ['systemKey' => 'nextOfKinName', 'type' => 'TEXT', 'lockedRequired' => true, 'column' => 'next_of_kin_name', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinRelationship', 'type' => 'SELECT', 'lockedRequired' => true, 'column' => 'next_of_kin_relationship', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinPhoneNumber', 'type' => 'PHONE', 'lockedRequired' => true, 'column' => 'next_of_kin_phone_number', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinAddress', 'type' => 'TEXTAREA', 'lockedRequired' => true, 'column' => 'next_of_kin_address', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinEmail', 'type' => 'EMAIL', 'lockedRequired' => false, 'column' => 'next_of_kin_email', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinAlternatePhoneNumber', 'type' => 'PHONE', 'lockedRequired' => false, 'column' => 'next_of_kin_alt_phone', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinOccupation', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'next_of_kin_occupation', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'nextOfKinWorkplace', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'next_of_kin_workplace', 'defaultStepKey' => 'NEXT_OF_KIN'],
            ['systemKey' => 'isNextOfKinPrimaryContact', 'type' => 'BOOLEAN', 'lockedRequired' => false, 'column' => 'is_next_of_kin_primary_contact', 'defaultStepKey' => 'NEXT_OF_KIN'],

            ['systemKey' => 'passport', 'type' => 'FILE', 'lockedRequired' => true, 'column' => 'documents', 'defaultStepKey' => 'DOCUMENTS'],
            ['systemKey' => 'firstSchoolLeaving', 'type' => 'FILE', 'lockedRequired' => false, 'column' => 'documents', 'defaultStepKey' => 'DOCUMENTS'],
            ['systemKey' => 'oLevel', 'type' => 'FILE', 'lockedRequired' => false, 'column' => 'documents', 'defaultStepKey' => 'DOCUMENTS'],
            ['systemKey' => 'otherDocuments', 'type' => 'FILE', 'lockedRequired' => false, 'column' => 'documents', 'defaultStepKey' => 'DOCUMENTS'],

            ['systemKey' => 'awaitingResult', 'type' => 'BOOLEAN', 'lockedRequired' => false, 'column' => 'awaiting_result', 'defaultStepKey' => 'QUALIFICATION_FIELDS'],
            ['systemKey' => 'combinedResult', 'type' => 'RADIO', 'lockedRequired' => false, 'column' => 'combined_result', 'defaultStepKey' => 'QUALIFICATION_FIELDS'],

            ['systemKey' => 'firstSittingType', 'type' => 'SELECT', 'optionsSource' => 'EXAM_TYPES', 'lockedRequired' => false, 'column' => 'first_sitting_type', 'defaultStepKey' => 'EXAM_SITTING'],
            ['systemKey' => 'firstSittingYear', 'type' => 'YEAR', 'lockedRequired' => false, 'column' => 'first_sitting_year', 'defaultStepKey' => 'EXAM_SITTING'],
            ['systemKey' => 'firstSittingExamNumber', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'first_sitting_exam_number', 'defaultStepKey' => 'EXAM_SITTING'],
            ['systemKey' => 'secondSittingType', 'type' => 'SELECT', 'optionsSource' => 'EXAM_TYPES', 'lockedRequired' => false, 'column' => 'second_sitting_type', 'defaultStepKey' => 'EXAM_SITTING'],
            ['systemKey' => 'secondSittingYear', 'type' => 'YEAR', 'lockedRequired' => false, 'column' => 'second_sitting_year', 'defaultStepKey' => 'EXAM_SITTING'],
            ['systemKey' => 'secondSittingExamNumber', 'type' => 'TEXT', 'lockedRequired' => false, 'column' => 'second_sitting_exam_number', 'defaultStepKey' => 'EXAM_SITTING'],

            ['systemKey' => 'firstSittingResult', 'type' => 'FILE', 'lockedRequired' => false, 'column' => 'documents', 'defaultStepKey' => 'QUALIFICATION_DOCUMENTS'],
            ['systemKey' => 'secondSittingResult', 'type' => 'FILE', 'lockedRequired' => false, 'column' => 'documents', 'defaultStepKey' => 'QUALIFICATION_DOCUMENTS'],

            // 2026-12-05: the cohort the applicant joins (a certificate programme's
            // ND/HND, ...). A SELECT whose option values are cohort codes (or ids)
            // of the chosen programme; becomes the new student's cohort.
            ['systemKey' => 'cohortId', 'type' => 'SELECT', 'lockedRequired' => false, 'column' => 'cohort_id', 'defaultStepKey' => 'PERSONAL_INFO'],
        ];
    }

    public static function find(string $systemKey): ?array
    {
        return collect(self::all())->firstWhere('systemKey', $systemKey);
    }

    public static function isKnown(string $systemKey): bool
    {
        return self::find($systemKey) !== null;
    }

    /** @return list<string> every systemKey with lockedRequired=true. */
    public static function lockedRequiredKeys(): array
    {
        return collect(self::all())->where('lockedRequired', true)->pluck('systemKey')->values()->all();
    }
}
