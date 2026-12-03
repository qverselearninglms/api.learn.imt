<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetDefaultGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gatewayId' => ['nullable', 'integer', 'exists:payment_gateways,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
