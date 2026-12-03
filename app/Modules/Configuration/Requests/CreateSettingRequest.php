<?php

namespace App\Modules\Configuration\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'max:100'],
            'value' => ['required', 'string'],
            'group' => ['required', 'string', 'max:50'],
        ];
    }
}
