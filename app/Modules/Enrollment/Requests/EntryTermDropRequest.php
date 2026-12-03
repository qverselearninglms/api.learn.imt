<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /enrollments/entry-term/students/{studentId}/drop: omit enrollmentIds to drop every wrong registration. */
class EntryTermDropRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enrollmentIds' => ['sometimes', 'array', 'min:1'],
            'enrollmentIds.*' => ['integer', 'distinct'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
