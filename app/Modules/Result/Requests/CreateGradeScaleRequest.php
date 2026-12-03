<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateGradeScaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'grade' => ['required', 'string', 'max:2', 'unique:grade_scales,grade'],
            'minScore' => ['required', 'numeric', 'min:0', 'max:100'],
            'maxScore' => ['required', 'numeric', 'min:0', 'max:100', 'gte:minScore'],
            'gradePoint' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:50'],
        ];
    }
}
