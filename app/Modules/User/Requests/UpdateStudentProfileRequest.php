<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /users/students/me/profile and /users/students/{student}/profile (2026-11-26) */
class UpdateStudentProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dateOfBirth' => ['sometimes', 'date', 'before:-10 years', 'after:1920-01-01'],
            'gender' => ['sometimes', Rule::in(['MALE', 'FEMALE', 'male', 'female'])],
            'stateOfOrigin' => ['sometimes', 'string', 'min:2', 'max:50'],
            'lgaOfOrigin' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phoneNumber' => ['sometimes', 'string', 'min:7', 'max:20'],
            'guardianName' => ['sometimes', 'string', 'min:2', 'max:200'],
            'guardianPhone' => ['sometimes', 'string', 'min:7', 'max:20'],
            'guardianEmail' => ['sometimes', 'nullable', 'email', 'max:255'],
            'guardianAddress' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
