<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/unassigned/{id}/assign (2026-12-03): an invoice of theirs, or a fee type to invoice. */
class AssignUnassignedPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['required', 'integer', 'exists:users,id'],
            'invoiceId' => ['nullable', 'integer', 'required_without:feeTypeId'],
            'feeTypeId' => ['nullable', 'integer', 'required_without:invoiceId'],
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'note' => ['nullable', 'string', 'max:400'],
        ];
    }
}
