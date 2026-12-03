<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStudentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'GRADUATED', 'WITHDRAWN', 'SUSPENDED', 'RUSTICATED', 'DEFERRED'])],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            'currentLevelId' => ['nullable', 'integer', 'exists:levels,id'],
            'level' => ['nullable', 'integer'],
            'facultyName' => ['nullable', 'string'],
            'departmentName' => ['nullable', 'string'],
            // Major-Program Scoping enforcement (added 2026-09-14) — see
            // ScopesByMajorProgram::resolveMajorProgramScopeIds().
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
