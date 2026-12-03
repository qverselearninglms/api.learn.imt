<?php

namespace App\Modules\Fee\Requests;

use App\Modules\Fee\Services\GatewayProviderCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreatePaymentGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::in(array_column(GatewayProviderCatalog::all(), 'provider'))],
            'displayName' => ['required', 'string', 'max:120'],
            'environment' => ['sometimes', Rule::in(['LIVE', 'TEST'])],
            'isEnabled' => ['sometimes', 'boolean'],
            'credentials' => ['sometimes', 'array'],
            'credentials.*' => ['nullable', 'string'],
        ];
    }
}
