<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/{payment}/session: sessionId null hands it back to the automatic rule. */
class PaymentSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sessionId' => ['present', 'nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
