<?php

namespace App\Modules\Clearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateClearanceTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50', 'unique:clearance_types,name'],
            'description' => ['nullable', 'string'],
        ];
    }
}
