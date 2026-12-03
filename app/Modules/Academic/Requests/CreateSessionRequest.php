<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Major-Program Scoping, SCHEMA_CHANGES.md §2 — uniqueness on
            // name widened to (name, majorProgramId), so two different
            // major programs can each independently run a "2026/2027"
            // session.
            'name' => [
                'required', 'string', 'max:20',
                Rule::unique('academic_sessions', 'name')->where(fn($query) => $query->where('major_program_id', $this->input('majorProgramId'))),
            ],
            'startDate' => ['required', 'date'],
            'endDate' => ['required', 'date', 'after:startDate'],
            'isActive' => ['sometimes', 'boolean'],
            // Nullable during rollout — null = institution-wide shared
            // session, today's exact behavior.
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
        ];
    }
}
