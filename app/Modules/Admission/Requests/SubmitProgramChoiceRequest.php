<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Choice Program" step — academicSessionId identifies the applicant's
 * selected open-cycle session; startTerm remains accepted for compatibility
 * and display while the session relation is the authoritative value.
 */
class SubmitProgramChoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'entryMode' => ['required', 'in:UTME,DIRECT_ENTRY,TRANSFER'],
            'studyMode' => ['required', 'in:online,offline'],
            'academicSessionId' => ['sometimes', 'integer', 'exists:academic_sessions,id'],
            'startTerm' => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
    }
}
