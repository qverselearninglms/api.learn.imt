<?php

namespace App\Modules\User\Requests;

use App\Modules\User\Services\StudentProgrammeDetailsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /users/students/programme-details/fill (2026-11-26) */
class FillProgrammeDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentIds' => ['required', 'array', 'min:1', 'max:500'],
            'studentIds.*' => ['integer', 'distinct'],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            'entryMode' => ['nullable', Rule::in(StudentProgrammeDetailsService::ENTRY_MODES)],
            'studyMode' => ['nullable', Rule::in(StudentProgrammeDetailsService::STUDY_MODES)],
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            // false (default): only empty fields are filled; true: the values given replace what is there.
            'overwrite' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:400'],
        ];
    }
}
