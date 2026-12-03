<?php

namespace App\Modules\Progression\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Session move-on repair (2026-11-28): preview and apply. */
class SessionRepairRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sourceSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'targetSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            'cutoff' => ['sometimes', 'nullable', 'date'],
            // Students moved although their records check isn't READY (2026-11-28).
            'overrideStudentIds' => ['sometimes', 'array'],
            'overrideStudentIds.*' => ['integer'],
            'confirmTargetSessionName' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:50'],
        ];
    }
}
