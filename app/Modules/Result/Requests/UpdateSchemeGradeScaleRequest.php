<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSchemeGradeScaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'grade' => ['sometimes', 'string', 'max:2'],
            'minScore' => ['sometimes', 'numeric', 'between:0,100'],
            'maxScore' => ['sometimes', 'numeric', 'between:0,100'],
            'gradePoint' => ['nullable', 'numeric', 'between:0,9.99'],
            'description' => ['nullable', 'string', 'max:50'],
        ];
    }
}
