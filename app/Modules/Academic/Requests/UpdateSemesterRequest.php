<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSemesterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'academicSessionId' => ['sometimes', 'integer', 'exists:academic_sessions,id'],
            'name' => ['sometimes', 'string', 'max:30'],
            'startDate' => ['sometimes', 'date'],
            'endDate' => ['sometimes', 'date'],
            'registrationStart' => ['sometimes', 'nullable', 'date'],
            'registrationEnd' => ['sometimes', 'nullable', 'date'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
