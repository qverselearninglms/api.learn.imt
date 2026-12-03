<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProgramSchemeOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gradingSchemeId' => ['present', 'nullable', 'integer', 'exists:grading_schemes,id'],
        ];
    }
}
