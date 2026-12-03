<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateHostelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('hostel')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('hostels', 'name')->ignore($id)],
            'hostelType' => ['sometimes', 'in:male,female'],
            'address' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
