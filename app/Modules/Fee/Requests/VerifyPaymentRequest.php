<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body is only consulted for a non-GATEWAY (offline) payment being manually
 * reconciled by an admin/staff member — PaymentService::verifyPayment()
 * always re-checks a GATEWAY payment against Credo server-side and ignores
 * this payload entirely for that path, so every field here stays optional.
 */
class VerifyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:success,failed'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'gatewayResponse' => ['nullable'],
        ];
    }
}
