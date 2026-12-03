<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListAdmissionsRequest extends FormRequest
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
            'status' => ['nullable', 'in:OFFERED,ACCEPTED,DECLINED,EXPIRED'],
            // Major-Program Scoping, added 2026-09-22 — resolved/enforced
            // in the controller via ScopesByMajorProgram, not here; this
            // just lets it through validation.
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
