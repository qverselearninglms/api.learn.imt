<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateSemesterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'academicSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'name' => ['required', 'string', 'max:30'],
            'startDate' => ['required', 'date'],
            'endDate' => ['required', 'date', 'after:startDate'],
            'isActive' => ['sometimes', 'boolean'],
            'registrationStart' => ['nullable', 'date'],
            'registrationEnd' => ['nullable', 'date'],
        ];
    }
}
