<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetGatewayAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gatewayId' => ['nullable', 'integer', 'exists:payment_gateways,id'],
            'fallbackGatewayId' => ['nullable', 'integer', 'exists:payment_gateways,id', 'different:gatewayId', 'required_if:autoFailover,true'],
            'autoFailover' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
