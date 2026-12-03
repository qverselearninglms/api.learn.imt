<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateBlockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'floors' => ['required', 'integer', 'min:1'],
        ];
    }
}
