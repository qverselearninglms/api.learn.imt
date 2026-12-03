<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An admission_applications row from an old-portal application form and the
 * person who filled it (an application_payments or users row). Shared by the
 * Applicants step and the application-form backfill (2026-12-02), so both
 * fill an application the same way.
 */
final class LegacyApplicationRow
{
    /**
     * @param  object  $person  old application_payments or users row
     * @param  object  $form  old application_forms row
     * @return array{0: array<string, mixed>, 1: list<string>} [row, fields that got a placeholder]
     */
    public static function build(object $person, object $form, int $userId, int $sessionId, string $sessionName, int $programId,
        string $status, string $applicationNumber, string $personKey): array
    {
        $d = config('legacy_migration.defaults');
        $defaulted = [];
        $req = function (string $field, mixed $value, mixed $default) use (&$defaulted) {
            if ($value === null || $value === '') {
                $defaulted[] = $field;

                return $default;
            }

            return $value;
        };

        // No next of kin on the old form (2026-12-02): the sponsor stands in,
        // unless the applicant sponsored themselves or an employer did.
        $firstName = LegacyValues::text($person->first_name ?? null, 100) ?? '';
        $lastName = LegacyValues::text($person->last_name ?? null, 100) ?? '';
        $kin = self::sponsorAsNextOfKin($form->sponsor_name ?? null, $form->sponsor_relationship ?? null, $firstName, $lastName)
            ? [
                'name' => LegacyValues::text($form->sponsor_name ?? null, 200),
                'relationship' => LegacyValues::text($form->sponsor_relationship ?? null, 30),
                'phone' => LegacyValues::phone($form->sponsor_phone_number ?? null),
                'address' => LegacyValues::text($form->sponsor_contact_address ?? null, 65000),
                'email' => LegacyValues::email($form->sponsor_email ?? null),
            ]
            : ['name' => null, 'relationship' => null, 'phone' => null, 'address' => null, 'email' => null];

        $row = [
            'user_id' => $userId,
            'application_number' => $applicationNumber,
            'session_id' => $sessionId,
            'program_id' => $programId,
            'entry_mode' => 'UTME',
            'first_name' => $req('first_name', LegacyValues::text($person->first_name ?? null, 100), 'Unknown'),
            'middle_name' => LegacyValues::text($person->other_name ?? null, 100),
            'last_name' => $req('last_name', LegacyValues::text($person->last_name ?? null, 100), 'Unknown'),
            'email' => DB::table('users')->where('id', $userId)->value('email') ?? (LegacyValues::email($person->email ?? null) ?? 'unknown@'.config('legacy_migration.placeholder_email_domain')),
            'phone_number' => $req('phone_number', LegacyValues::phone($person->phone_number ?? null), $d['phone']),
            'date_of_birth' => $req('date_of_birth', LegacyValues::date($form->dob ?? null) ?? LegacyValues::date($person->dob ?? null), $d['date_of_birth']),
            'gender' => $req('gender', LegacyValues::gender($form->gender ?? null) ?? LegacyValues::gender($person->gender ?? null), $d['gender']),
            'nationality' => LegacyValues::text($person->nationality ?? null, 60) ?? 'Nigerian',
            'state_of_origin' => $req('state_of_origin', LegacyValues::text($person->state ?? null, 50), $d['state_of_origin']),
            'lga_of_origin' => $req('lga_of_origin', LegacyValues::text($form->lga ?? null, 100), $d['lga_of_origin']),
            'religion' => $req('religion', LegacyValues::text($form->religion ?? null, 30), 'Not provided'),
            'hometown' => $req('hometown', LegacyValues::text($form->hometown ?? null, 100), 'Not provided'),
            'hometown_address' => $req('hometown_address', LegacyValues::text($form->hometown_address ?? null, 65000), $d['address']),
            'contact_address' => $req('contact_address', LegacyValues::text($form->contact_address ?? null, 65000), $d['address']),
            'has_disability' => ! in_array(Str::lower(trim((string) ($form->disability ?? ''))), ['', 'no', 'none', 'nil', 'n/a', 'false', '0'], true),
            'disability' => LegacyValues::text(trim(($form->disability ?? '').' '.($form->other_disability ?? '')), 200),
            'has_sponsor' => (bool) ($form->has_sponsor ?? $person->has_sponsor ?? false),
            'sponsor_name' => LegacyValues::text($form->sponsor_name ?? null, 200),
            'sponsor_relationship' => LegacyValues::text($form->sponsor_relationship ?? null, 30),
            'sponsor_email' => LegacyValues::email($form->sponsor_email ?? null),
            'sponsor_contact_address' => LegacyValues::text($form->sponsor_contact_address ?? null, 65000),
            'sponsor_phone_number' => LegacyValues::phone($form->sponsor_phone_number ?? null),
            'next_of_kin_name' => $req('next_of_kin_name', LegacyValues::text($form->next_of_kin_name ?? null, 200) ?? $kin['name'], $d['guardian_name']),
            'next_of_kin_relationship' => $req('next_of_kin_relationship', LegacyValues::text($form->next_of_kin_relationship ?? null, 30) ?? $kin['relationship'], 'Not provided'),
            'next_of_kin_phone_number' => $req('next_of_kin_phone_number', LegacyValues::phone($form->next_of_kin_phone_number ?? null) ?? $kin['phone'], $d['guardian_phone']),
            'next_of_kin_address' => $req('next_of_kin_address', LegacyValues::text($form->next_of_kin_address ?? null, 65000) ?? $kin['address'], $d['address']),
            'next_of_kin_email' => LegacyValues::email($form->next_of_kin_email ?? null) ?? $kin['email'],
            'is_next_of_kin_primary_contact' => (bool) ($form->is_next_of_kin_primary_contact ?? false),
            'next_of_kin_alt_phone' => LegacyValues::phone($form->next_of_kin_alternate_phone_number ?? null),
            'next_of_kin_occupation' => LegacyValues::text($form->next_of_kin_occupation ?? null, 100),
            'next_of_kin_workplace' => LegacyValues::text($form->next_of_kin_workplace ?? null, 100),
            'awaiting_result' => (bool) ($form->awaiting_result ?? false),
            'first_sitting_type' => LegacyValues::text($form->first_sitting_type ?? null, 30),
            'first_sitting_year' => LegacyValues::text((string) ($form->first_sitting_year ?? ''), 4),
            'first_sitting_exam_number' => LegacyValues::text($form->first_sitting_exam_number ?? null, 30),
            'second_sitting_type' => LegacyValues::text($form->second_sitting_type ?? null, 30),
            'second_sitting_year' => LegacyValues::text((string) ($form->second_sitting_year ?? ''), 4),
            'second_sitting_exam_number' => LegacyValues::text($form->second_sitting_exam_number ?? null, 30),
            'start_term' => LegacyValues::text($form->startTerm ?? null, 30) ?? $sessionName,
            'study_mode' => 'online',
            'agreed_to_terms' => Str::upper((string) ($form->agreeToTerms ?? '')) === 'TRUE',
            'status' => $status,
            'review_comments' => LegacyValues::text($person->reason_for_denial ?? null, 65000),
            // Everything the old form had that has no column here, verbatim.
            'custom_fields' => json_encode(array_filter([
                $personKey => $person->id,
                'legacyApplicationFormId' => $form->id,
                'firstSittingResult' => $form->first_sitting_result ?? null,
                'secondSittingResult' => $form->second_sitting_result ?? null,
                'firstSitting' => $form->first_sitting ?? null,
                'secondSitting' => $form->second_sitting ?? null,
                'otherDocuments' => $form->other_documents ?? null,
                'degreeTranscript' => $form->degree_transcript ?? null,
                'oLevel' => $form->o_level ?? null,
                'firstSchoolLeaving' => $form->first_school_leaving ?? null,
                'passport' => $form->passport ?? null,
                'personalStatement' => $form->personalStatement ?? null,
                'workExperience' => $form->workExperience ?? null,
                'currentPosition' => $form->currentPosition ?? null,
                'company' => $form->company ?? null,
                'legacyForm' => array_filter(
                    collect(config('legacy_schema_map.tables.application_forms', []))
                        ->filter(fn ($dest) => $dest === 'custom:admission_applications.custom_fields.legacyForm')
                        ->keys()->mapWithKeys(fn ($column) => [$column => $form->{$column} ?? null])->all(),
                    fn ($v) => $v !== null && $v !== '',
                ) ?: null,
            ], fn ($v) => $v !== null && $v !== ''), JSON_UNESCAPED_SLASHES),
        ];

        return [$row, $defaulted];
    }

    /**
     * Whether a sponsor can stand in as next of kin (2026-12-02): a named
     * person who isn't the applicant ("self", or the applicant's own name)
     * and isn't an employer or organisation.
     */
    public static function sponsorAsNextOfKin(?string $sponsorName, ?string $relationship, string $firstName, string $lastName): bool
    {
        $name = Str::lower(trim((string) $sponsorName));
        $rel = Str::lower(trim((string) $relationship));
        if ($name === '' || in_array($name, ['self', 'nil', 'none', 'n/a', 'not provided'], true)) {
            return false;
        }
        if (str_contains($rel, 'self') || str_contains($name, 'self')) {
            return false;
        }
        $own = array_filter([Str::lower(trim($firstName)), Str::lower(trim($lastName))]);
        $words = preg_split('/[^a-z0-9-]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        if ($own !== [] && array_diff($own, $words) === []) {
            return false;
        }
        if (in_array($rel, ['staff', 'employer', 'director', 'company', 'organisation', 'organization', 'boss', 'manager'], true)) {
            return false;
        }

        return preg_match('/\b(ltd|limited|plc|inc|institute|company|enterprises?|ventures|foundation|church|ministry|university|college|bank|services)\b/', $name) !== 1;
    }
}
