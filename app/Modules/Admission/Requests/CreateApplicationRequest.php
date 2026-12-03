<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * admission_README.md "CreateApplicationDto" + the conditional validation matrix
 * from admission_workflow.md §1. `entry_mode`, `session_id`, `program_id`,
 * `first_name`, `last_name`, `email`, `phone_number`, `state_of_origin` are NOT
 * in the README's DTO snippet but ARE non-nullable columns on `admission_applications`
 * with no default — the DTO snippet is incomplete relative to the schema it's meant
 * to produce (confirmed against StudentTestSeeder, which populates the same fields).
 * They're included here as required so the record can actually be created.
 */
class CreateApplicationRequest extends FormRequest
{
    // heic/heif: the default photo format on iPhones/Macs - confirmed
    // 2026-09-14 that this server's libmagic correctly detects real HEIC
    // content (image/heic) rather than assumed, since content-sniffed
    // mime detection for this format is a known gap on some Linux hosts.
    // Re-applied 2026-10-05 after the run_api merge reverted this file to
    // its pre-fix state.
    private const ALLOWED_MIMES = 'jpeg,jpg,png,webp,heic,heif,pdf,doc,docx';
    private const MAX_FILE_KB = 5120;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * BACKEND_WORK_STILL_NEEDED (2026-09-14) B1 — the frontend submits dynamic
     * answers as `custom_fields[key]` (snake_case, multipart bracket
     * notation) on this endpoint, but validation only ever looked at
     * `customFields` (camelCase) — applicants' program-specific answers
     * were silently dropped at submission. Accept either key; prefer
     * `custom_fields` when both happen to be present (the real caller only
     * ever sends one).
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('customFields') && $this->has('custom_fields')) {
            $this->merge(['customFields' => $this->input('custom_fields')]);
        }
    }

    public function rules(): array
    {
        return [
            // Not in the documented DTO but required by the schema (see class docblock).
            'entryMode' => ['required', 'in:UTME,DIRECT_ENTRY,TRANSFER'],
            'sessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'firstName' => ['required', 'string', 'max:100'],
            'middleName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phoneNumber' => ['required', 'string', 'max:20'],
            'nationality' => ['nullable', 'string', 'max:60'],
            // Dynamic Admission (added 2026-09-14) — every rule below that
            // was 'required' switches to 'required_without:answers': the
            // FORM steps' shape becomes config-driven the moment a caller
            // sends the new `answers[stepKey][fieldKey]` payload (README
            // §5's transition rule — the old flat keys keep working,
            // unchanged, until then). programId/sessionId/entryMode/
            // firstName/lastName/email/phoneNumber/agreeToTerms stay
            // required either way — they're not part of the resolvable
            // FORM steps (program choice and identity are handled
            // elsewhere in the design).
            'stateOfOrigin' => ['required_without:answers', 'string', 'max:50'],

            // Step 1
            'lga' => ['required_without:answers', 'string', 'max:100'],
            'religion' => ['required_without:answers', 'in:Christianity,Islam,Traditional,Other'],
            'dob' => ['required_without:answers', 'date'],
            'gender' => ['required_without:answers', 'in:MALE,FEMALE'],
            'hometown' => ['required_without:answers', 'string', 'max:100'],
            'hometown_address' => ['required_without:answers', 'string', 'min:10'],
            'contact_address' => ['required_without:answers', 'string', 'min:10'],
            'has_disability' => ['required_without:answers', 'boolean'],
            'disability' => ['nullable', 'string', 'max:200'],

            // Step 2 (conditional — enforced in withValidator)
            'has_sponsor' => ['required_without:answers', 'boolean'],
            'sponsor_name' => ['nullable', 'string', 'max:200'],
            'sponsor_relationship' => ['nullable', 'string', 'max:30'],
            'sponsor_email' => ['nullable', 'email', 'max:255'],
            'sponsor_contact_address' => ['nullable', 'string', 'min:10'],
            'sponsor_phone_number' => ['nullable', 'string', 'min:10', 'max:20'],

            // Step 3
            'next_of_kin_name' => ['required_without:answers', 'string', 'max:200'],
            'next_of_kin_relationship' => ['required_without:answers', 'in:Parent,Sibling,Spouse,Guardian,Uncle,Aunt,Other'],
            'next_of_kin_phone_number' => ['required_without:answers', 'string', 'max:20'],
            'next_of_kin_address' => ['required_without:answers', 'string', 'min:10'],
            'next_of_kin_email' => ['nullable', 'email', 'max:255'],
            'is_next_of_kin_primary_contact' => ['nullable', 'boolean'],
            'next_of_kin_alternate_phone_number' => ['nullable', 'string', 'max:20'],
            'next_of_kin_occupation' => ['nullable', 'string', 'max:100'],
            'next_of_kin_workplace' => ['nullable', 'string', 'max:100'],

            // Step 4 — Documents (files)
            'passport' => ['nullable', 'file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],
            'first_school_leaving' => ['nullable', 'file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],
            'o_level' => ['nullable', 'file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],
            'other_documents' => ['nullable', 'array', 'max:5'],
            'other_documents.*' => ['file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],

            // Step 5 (conditional)
            'combined_result' => ['nullable', 'in:single_result,combined_result,'],
            'awaiting_result' => ['required_without:answers', 'boolean'],

            // Step 6 (conditional)
            'first_sitting_type' => ['nullable', 'in:WAEC,NECO,NABTEB,GCE'],
            'first_sitting_year' => ['nullable', 'string', 'size:4'],
            'first_sitting_exam_number' => ['nullable', 'string', 'max:30'],
            'second_sitting_type' => ['nullable', 'in:WAEC,NECO,NABTEB,GCE'],
            'second_sitting_year' => ['nullable', 'string', 'size:4'],
            'second_sitting_exam_number' => ['nullable', 'string', 'max:30'],

            // Step 7 — Qualification Documents (files, conditional)
            'first_sitting_result' => ['nullable', 'file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],
            'second_sitting_result' => ['nullable', 'file', "mimes:" . self::ALLOWED_MIMES, 'max:' . self::MAX_FILE_KB],

            // Step 8
            'startTerm' => ['required', 'string', 'max:30'],
            'studyMode' => ['required', 'in:online,offline'],
            'agreeToTerms' => ['required', 'accepted'],

            // Optional at initial submission — admission_README.md addendum §1:
            // "an applicant can list prior qualifications at submission time".
            'academic_records' => ['nullable', 'array'],
            'academic_records.*.institution' => ['required', 'string', 'max:200'],
            'academic_records.*.qualification' => ['required', 'string', 'max:100'],
            'academic_records.*.year_obtained' => ['required', 'string', 'size:4'],
            'academic_records.*.grade' => ['required', 'string', 'max:50'],
            'academic_records.*.certificate_url' => ['nullable', 'string'],

            // Multi-Program Platform §B — loose here; the real validation
            // (against this program's resolved AdmissionFormField defs)
            // happens in ApplicationService::validateAndBuildCustomFields().
            'customFields' => ['nullable', 'array'],

            // Dynamic Admission, API_CONTRACTS.md §3.4 — loose here too;
            // real per-field validation (required/visibleWhen/type rules)
            // happens in ApplicationFormResolver against this program's
            // resolved FORM steps, same division of responsibility as
            // customFields above. `answers[stepKey][fieldKey]` for
            // non-file values; FILE-type fields arrive the same way any
            // other multipart file does, at the flat key
            // `answers[stepKey][fieldKey]` — Laravel's multipart parser
            // hands those back as UploadedFile instances inside the same
            // nested array, no separate top-level key needed.
            'answers' => ['sometimes', 'array'],
        ];
    }

    /**
     * Conditional Validation Matrix, admission_workflow.md §1 — mirrors the
     * frontend's superRefine logic. Done here rather than via required_if
     * because multipart boolean fields arrive as strings ("true"/"1") and
     * required_if's raw string comparison is unreliable across clients.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // Dynamic Admission — this whole conditional matrix is the old
            // flat-key path's own rules; the answers-based path validates
            // its own required/visibleWhen rules inside
            // ApplicationFormResolver instead.
            if ($this->has('answers')) {
                return;
            }

            if ($this->boolean('has_disability')) {
                $disability = trim((string) $this->input('disability'));

                if ($disability === '' || Str::lower($disability) === 'none') {
                    $validator->errors()->add('disability', 'Disability description is required.');
                }
            }

            if ($this->boolean('has_sponsor')) {
                foreach (['sponsor_name', 'sponsor_relationship', 'sponsor_email', 'sponsor_contact_address', 'sponsor_phone_number'] as $field) {
                    if (trim((string) $this->input($field)) === '') {
                        $validator->errors()->add($field, 'This field is required when a sponsor is provided.');
                    }
                }
            }

            if (! $this->boolean('awaiting_result')) {
                foreach (['combined_result', 'first_sitting_type', 'first_sitting_year', 'first_sitting_exam_number'] as $field) {
                    if (trim((string) $this->input($field)) === '') {
                        $validator->errors()->add($field, 'This field is required unless a result is still awaited.');
                    }
                }

                if (! $this->hasFile('first_sitting_result')) {
                    $validator->errors()->add('first_sitting_result', 'The first sitting result file is required unless a result is still awaited.');
                }
            }

            if ($this->input('combined_result') === 'combined_result') {
                foreach (['second_sitting_type', 'second_sitting_year', 'second_sitting_exam_number'] as $field) {
                    if (trim((string) $this->input($field)) === '') {
                        $validator->errors()->add($field, 'This field is required for a combined result.');
                    }
                }

                if (! $this->hasFile('second_sitting_result')) {
                    $validator->errors()->add('second_sitting_result', 'The second sitting result file is required for a combined result.');
                }
            }
        });
    }
}
