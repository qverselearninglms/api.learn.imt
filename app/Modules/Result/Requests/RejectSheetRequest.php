<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'remarks' => ['required', 'string', 'max:500'],
        ];
    }
}
