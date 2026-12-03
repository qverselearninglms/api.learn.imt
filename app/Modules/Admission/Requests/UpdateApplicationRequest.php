<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admissions/applications/:id — admission_README.md addendum §4:
 * the applicant's self-edit screen sends a nested partial payload grouped
 * as personal_info / academic_records / program_choice / documents, not
 * the flat field set the original DTO used. `documents` is accepted (so a
 * client sending the full nested shape back doesn't 422) but intentionally
 * not written anywhere — §5 gives documents their own dedicated add/replace
 * endpoints, which is the actual mechanism for changing them.
 */
class UpdateApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'personal_info' => ['sometimes', 'array'],
            'personal_info.first_name' => ['sometimes', 'string', 'max:100'],
            'personal_info.middle_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'personal_info.last_name' => ['sometimes', 'string', 'max:100'],
            'personal_info.date_of_birth' => ['sometimes', 'date'],
            'personal_info.gender' => ['sometimes', 'in:male,female'],
            'personal_info.nationality' => ['sometimes', 'string', 'max:60'],
            'personal_info.state_of_origin' => ['sometimes', 'string', 'max:50'],
            'personal_info.lga' => ['sometimes', 'string', 'max:100'],
            'personal_info.phone' => ['sometimes', 'string', 'max:20'],
            'personal_info.email' => ['sometimes', 'string', 'email', 'max:255'],
            'personal_info.address' => ['sometimes', 'string', 'min:10'],

            'academic_records' => ['sometimes', 'array'],
            'academic_records.*.institution' => ['required', 'string', 'max:200'],
            'academic_records.*.qualification' => ['required', 'string', 'max:100'],
            'academic_records.*.year_obtained' => ['required', 'string', 'size:4'],
            'academic_records.*.grade' => ['required', 'string', 'max:50'],
            'academic_records.*.certificate_url' => ['nullable', 'string'],

            'program_choice' => ['sometimes', 'array'],
            'program_choice.first_choice_program_id' => ['sometimes', 'integer', 'exists:programs,id'],
            'program_choice.second_choice_program_id' => ['sometimes', 'nullable', 'integer', 'exists:programs,id'],
            'program_choice.entry_mode' => ['sometimes', 'in:utme,direct_entry,transfer'],
            'program_choice.jamb_reg_no' => ['sometimes', 'nullable', 'string', 'max:15'],
            'program_choice.jamb_score' => ['sometimes', 'nullable', 'integer'],

            'documents' => ['sometimes', 'array'],

            // Multi-Program Platform §B — loose here; the real validation
            // (against this application's program's resolved
            // AdmissionFormField defs) happens in
            // ApplicationService::validateAndBuildCustomFields().
            'custom_fields' => ['sometimes', 'array'],
        ];
    }
}
