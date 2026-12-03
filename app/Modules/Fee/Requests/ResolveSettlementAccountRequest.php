<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResolveSettlementAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bankCode' => ['required', 'string'],
            'accountNumber' => ['required', 'digits:10'],
        ];
    }
}
