<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateGradingSchemeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'schemeType' => ['sometimes', 'in:CREDIT_WEIGHTED_GPA,SIMPLE_AVERAGE,PASS_FAIL'],
            'passMark' => ['nullable', 'numeric', 'between:0,100'],
            'caWeightPercent' => ['nullable', 'integer', 'between:0,100'],
            'examWeightPercent' => ['nullable', 'integer', 'between:0,100'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
