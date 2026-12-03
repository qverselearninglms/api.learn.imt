<?php

namespace App\Modules\LegacyMigration\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /legacy-migration/payments/{id}/credit (2026-11-29). */
class CreditLegacyPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['required', 'integer', 'exists:users,id'],
            'feeTypeId' => ['required', 'integer', 'exists:fee_types,id'],
            'sessionId' => ['sometimes', 'nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
