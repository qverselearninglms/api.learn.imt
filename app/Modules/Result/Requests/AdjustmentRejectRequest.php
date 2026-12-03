<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdjustmentRejectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:500'],
        ];
    }
}
