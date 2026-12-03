<?php

namespace App\Modules\Clearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApproveClearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'comments' => ['nullable', 'string'],
        ];
    }
}
