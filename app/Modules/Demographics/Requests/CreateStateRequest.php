<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateStateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'countryId' => ['required', 'integer', 'exists:countries,id'],
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('states', 'name')->where(fn($query) => $query->where('country_id', $this->input('countryId'))),
            ],
            'code' => ['nullable', 'string', 'max:10'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
