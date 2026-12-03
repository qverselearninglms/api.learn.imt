<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /users/students/readmissions/{readmission}/reverse (2026-12-03) */
class ReverseReadmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }
}
