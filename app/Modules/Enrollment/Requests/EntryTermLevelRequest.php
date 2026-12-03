<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /enrollments/entry-term/students/{studentId}/level */
class EntryTermLevelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'levelId' => ['required', 'integer', 'exists:levels,id'],
        ];
    }
}
