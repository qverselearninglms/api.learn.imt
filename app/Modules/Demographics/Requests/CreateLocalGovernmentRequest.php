<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateLocalGovernmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stateId' => ['required', 'integer', 'exists:states,id'],
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('local_governments', 'name')->where(fn($query) => $query->where('state_id', $this->input('stateId'))),
            ],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
