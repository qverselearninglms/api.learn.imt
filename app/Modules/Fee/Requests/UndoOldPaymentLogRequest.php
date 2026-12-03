<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /fees/payment-checks/old-log/undo: the applied receipts (payment ids) to undo. */
class UndoOldPaymentLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'paymentIds' => ['required', 'array', 'min:1', 'max:500'],
            'paymentIds.*' => ['integer', 'distinct'],
        ];
    }
}
