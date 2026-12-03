<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/unassigned/from-credo-export { transRefs? } (2026-12-03) */
class HoldUnassignedPaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transRefs' => ['nullable', 'array', 'max:500'],
            'transRefs.*' => ['string', 'max:120'],
        ];
    }
}
