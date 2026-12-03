<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertSplitRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => ['sometimes', 'integer', 'exists:split_rules,id'],
            'majorProgramId' => ['required', 'integer', 'exists:major_programs,id'],
            'feeTypeId' => ['nullable', 'integer', 'exists:fee_types,id'],
            'feeBearer' => ['sometimes', Rule::in(['CUSTOMER', 'INSTITUTION'])],
            'isActive' => ['sometimes', 'boolean'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.settlementAccountId' => ['required', 'integer', 'exists:settlement_accounts,id'],
            'entries.*.splitType' => ['required', Rule::in(['PERCENTAGE', 'FLAT'])],
            'entries.*.value' => ['required', 'numeric'],
            'entries.*.isDefault' => ['required', 'boolean'],
        ];
    }
}
