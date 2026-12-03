<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /users/students/deferments/{id}/approve|reject (2026-12-03); a rejection needs a note. */
class DecideDefermentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note' => [str_ends_with((string) $this->path(), '/reject') ? 'required' : 'nullable', 'string', 'min:5', 'max:2000'],
        ];
    }
}
