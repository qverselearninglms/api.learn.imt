<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCountryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $countryId = $this->route('country')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('countries', 'name')->ignore($countryId)],
            'code' => ['sometimes', 'nullable', 'string', 'size:2', Rule::unique('countries', 'code')->ignore($countryId)],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
