<?php

namespace App\Modules\Clearance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClearanceTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('clearanceType')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:50', Rule::unique('clearance_types', 'name')->ignore($id)],
            'description' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
