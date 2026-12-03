<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignLecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lecturerId' => ['required', 'integer', 'exists:lecturers,id'],
            'role' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
