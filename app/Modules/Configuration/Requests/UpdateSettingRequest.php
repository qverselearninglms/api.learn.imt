<?php

namespace App\Modules\Configuration\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'value' => ['sometimes', 'string'],
            'group' => ['sometimes', 'string', 'max:50'],
        ];
    }
}
