<?php

namespace App\Modules\User\Requests;

use App\Modules\User\Services\StudentRecordsCheckService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /users/students/records-check/fix (2026-11-28). */
class StudentRecordsFixRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(StudentRecordsCheckService::ACTIONS)],
            'studentIds' => ['required', 'array', 'min:1', 'max:1000'],
            'studentIds.*' => ['integer'],
            'upToSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
