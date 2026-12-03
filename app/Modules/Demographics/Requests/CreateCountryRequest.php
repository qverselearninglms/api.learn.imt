<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateCountryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'unique:countries,name'],
            'code' => ['nullable', 'string', 'size:2', 'unique:countries,code'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
