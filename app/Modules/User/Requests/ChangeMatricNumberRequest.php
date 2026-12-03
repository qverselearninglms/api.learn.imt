<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /users/students/{student}/matric-number (2026-11-29). */
class ChangeMatricNumberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'matricNumber' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9\/\-_.]+$/'],
            'updateMoodle' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['matricNumber.regex' => 'A matric number has only letters, digits and / - _ .'];
    }
}
