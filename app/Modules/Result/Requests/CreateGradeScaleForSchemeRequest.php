<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateGradeScaleForSchemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'grade' => ['required', 'string', 'max:2'],
            'minScore' => ['required', 'numeric', 'between:0,100'],
            'maxScore' => ['required', 'numeric', 'between:0,100', 'gte:minScore'],
            'gradePoint' => ['nullable', 'numeric', 'between:0,9.99'],
            'description' => ['nullable', 'string', 'max:50'],
        ];
    }
}
