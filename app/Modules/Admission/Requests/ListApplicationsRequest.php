<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListApplicationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            'status' => ['nullable', 'in:pending,under_review,approved,denied'],
            // Major-Program Scoping enforcement (added 2026-09-14) —
            // narrows within the caller's own scope; 403 OUT_OF_SCOPE if
            // this major program isn't in it. See
            // ScopesByMajorProgram::applyMajorProgramScope().
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
