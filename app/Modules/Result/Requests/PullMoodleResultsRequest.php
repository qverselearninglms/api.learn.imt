<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PullMoodleResultsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // B25/brief item 9 — a SESSION-structured major program has no
            // semester for the caller to name; academicSessionId resolves
            // to that session's one auto-managed semester server-side.
            'semesterId' => [Rule::requiredIf(fn () => ! $this->filled('academicSessionId')), 'nullable', 'integer', 'exists:semesters,id'],
            'academicSessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'courseOfferingIds' => ['nullable', 'array'],
            'courseOfferingIds.*' => ['integer', 'exists:course_offerings,id'],
        ];
    }
}
