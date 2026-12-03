<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/types/{feeType}/transfer (2026-11-28). */
class TransferFeeTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'toFeeTypeId' => ['required', 'integer', 'exists:fee_types,id'],
            'deleteAfter' => ['sometimes', 'boolean'],
        ];
    }
}
