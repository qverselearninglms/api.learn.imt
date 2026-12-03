<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePaymentGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // provider is immutable — any value sent here is ignored by the service, not validated against the catalog.
            'displayName' => ['sometimes', 'string', 'max:120'],
            'environment' => ['sometimes', Rule::in(['LIVE', 'TEST'])],
            'isEnabled' => ['sometimes', 'boolean'],
            'allowTestPayments' => ['sometimes', 'boolean'],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string'],
        ];
    }
}
