<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGradeScaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $gradeScaleId = $this->route('gradeScale')?->id;

        return [
            'grade' => ['sometimes', 'string', 'max:2', Rule::unique('grade_scales', 'grade')->ignore($gradeScaleId)],
            'minScore' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'maxScore' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'gradePoint' => ['sometimes', 'numeric', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
