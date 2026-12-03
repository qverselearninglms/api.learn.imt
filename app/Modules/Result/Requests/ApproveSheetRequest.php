<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApproveSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }
}
