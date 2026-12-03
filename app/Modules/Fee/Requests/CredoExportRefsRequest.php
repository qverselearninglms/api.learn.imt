<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Skip, or ask again about, Credo rows (by transaction reference). */
class CredoExportRefsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transRefs' => ['required', 'array', 'min:1', 'max:500'],
            'transRefs.*' => ['string', 'max:120'],
        ];
    }
}
