<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateSettlementAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'label' => ['required', 'string', 'max:120'],
            'bankCode' => ['required', 'string'],
            'accountNumber' => ['required', 'digits:10'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
