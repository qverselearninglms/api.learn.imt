<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResultPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'defaultGradingSchemeId' => ['nullable', 'integer', 'exists:grading_schemes,id'],
            'feeGateEnabled' => ['required', 'boolean'],
            'adjustmentApprovalThreshold' => ['nullable', 'numeric', 'between:0,100'],
            'totalRounding' => ['required', 'in:NONE,HALF_UP_INTEGER'],
            'autoPullEnabled' => ['required', 'boolean'],
        ];
    }
}
