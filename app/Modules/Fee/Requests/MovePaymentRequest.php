<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/{payment}/move { sessionId } (2026-11-29). */
class MovePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['sessionId' => ['required', 'integer', 'exists:academic_sessions,id']];
    }
}
