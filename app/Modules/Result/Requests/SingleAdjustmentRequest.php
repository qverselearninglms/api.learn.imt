<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SingleAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'component' => ['required', 'in:CA,EXAM'],
            'mode' => ['required', 'in:ADD,SET'],
            'value' => ['required', 'numeric', 'between:-100,100'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
