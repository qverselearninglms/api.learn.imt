<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateGradingSchemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'unique:grading_schemes,name'],
            'schemeType' => ['required', 'in:CREDIT_WEIGHTED_GPA,SIMPLE_AVERAGE,PASS_FAIL'],
            'passMark' => ['nullable', 'numeric', 'between:0,100'],
            'caWeightPercent' => ['nullable', 'integer', 'between:0,100'],
            'examWeightPercent' => ['nullable', 'integer', 'between:0,100'],
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
        ];
    }
}
