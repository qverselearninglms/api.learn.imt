<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Multi-Program Platform §C. */
class PushCohortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'academicSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'levelId' => ['nullable', 'integer', 'exists:levels,id'],
        ];
    }
}
