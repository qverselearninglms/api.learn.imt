<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitiatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'invoiceId' => ['required', 'integer', 'exists:invoices,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'in:BANK_TRANSFER,CARD,USSD,GATEWAY,GATEWAY_TRANSFER,GATEWAY_CARD'],
            'callbackUrl' => ['nullable', 'url'],
            'redirectUrl' => ['nullable', 'url'],
            // Only meaningful for method=GATEWAY (FCMB hosted checkout) — restricts
            // FCMB's own picker page to one channel instead of showing both.
            'payType' => ['nullable', 'in:CARD,TRANSFER'],
            // Only present for method=GATEWAY_CARD — raw card data, never
            // persisted or logged; see FcmbGatewayClient::buildCardAuth().
            'cardData' => ['required_if:method,GATEWAY_CARD', 'array'],
            'cardData.pan' => ['required_if:method,GATEWAY_CARD', 'string', 'digits_between:13,19'],
            'cardData.cvv' => ['required_if:method,GATEWAY_CARD', 'string', 'digits_between:3,4'],
            'cardData.expiryDate' => ['required_if:method,GATEWAY_CARD', 'string', 'regex:/^\d{2}\/\d{2}$/'],
            'cardData.pin' => ['required_if:method,GATEWAY_CARD', 'string', 'digits:4'],
        ];
    }
}
