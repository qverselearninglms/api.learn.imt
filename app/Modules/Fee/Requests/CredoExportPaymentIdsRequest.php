<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Keep, delete, or ask again about portal payments not in the Credo export. */
class CredoExportPaymentIdsRequest extends FormRequest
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
