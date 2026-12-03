<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/credo-export/add: Credo payments to record, each on the chosen invoice. */
class CredoExportAddRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.transRef' => ['required', 'string', 'max:120'],
            // An invoice of theirs, or a fee type to put it on a new (or their open) invoice.
            'items.*.invoiceId' => ['nullable', 'required_without:items.*.feeTypeId', 'integer', 'min:1'],
            'items.*.feeTypeId' => ['nullable', 'required_without:items.*.invoiceId', 'integer', 'min:1'],
            // The session it belongs to, chosen by the admin; omitted = worked out by the usual rules.
            'items.*.sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
