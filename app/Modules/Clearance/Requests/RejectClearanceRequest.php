<?php

namespace App\Modules\Clearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectClearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'comments' => ['required', 'string'],
        ];
    }
}
