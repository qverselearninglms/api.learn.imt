<?php

namespace App\Modules\Auth\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreatePermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resource' => [
                'required',
                'string',
                'max:100',
                Rule::unique('permissions', 'resource')->where(fn ($query) => $query->where('action', $this->input('action'))),
            ],
            'action' => ['required', 'string', 'max:50'],
            'module' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
        ];
    }
}
