<?php

namespace App\Modules\User\Requests;

use App\Modules\User\Services\StudentPlacementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /users/students/{student}/placement (2026-11-26) */
class UpdatePlacementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'levelNumber' => ['sometimes', 'nullable', 'integer', 'min:100', 'max:900'],
            // null = back to the session of their admission.
            'entrySessionId' => ['sometimes', 'nullable', 'integer', 'exists:academic_sessions,id'],
            'programId' => ['sometimes', 'integer', 'exists:programs,id'],
            'entryMode' => ['sometimes', Rule::in(StudentPlacementService::ENTRY_MODES)],
            'modeOfStudy' => ['sometimes', Rule::in(StudentPlacementService::MODES)],
            'status' => ['sometimes', Rule::in(StudentPlacementService::STATUSES)],
            'matricNumber' => ['sometimes', 'string', 'max:30'],
            'oldRegNumber' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'min:3', 'max:400'],
        ];
    }
}
