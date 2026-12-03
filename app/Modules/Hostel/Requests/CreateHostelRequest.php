<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateHostelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'unique:hostels,name'],
            'hostelType' => ['required', 'in:male,female'],
            'address' => ['nullable', 'string'],
        ];
    }
}
