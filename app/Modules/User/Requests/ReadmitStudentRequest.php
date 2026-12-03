<?php

namespace App\Modules\User\Requests;

use App\Modules\User\Services\ReadmissionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /users/students/{student}/readmission (2026-12-03) */
class ReadmitStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resumeSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            // Required for programmes that have levels; the service checks it against the offered levels.
            'levelNumber' => ['nullable', 'integer', 'min:100', 'max:900'],
            'approvalAuthority' => ['required', Rule::in(ReadmissionService::AUTHORITIES)],
            'approvalReference' => ['required', 'string', 'min:2', 'max:100'],
            'approvalDate' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'conditions' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
