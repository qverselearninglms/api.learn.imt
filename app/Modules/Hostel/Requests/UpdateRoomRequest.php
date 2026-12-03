<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'roomNumber' => ['sometimes', 'string', 'max:10'],
            'floor' => ['sometimes', 'integer', 'min:0'],
            'capacity' => ['sometimes', 'integer', 'min:1'],
            'roomType' => ['sometimes', 'string', 'max:20'],
            'isAvailable' => ['sometimes', 'boolean'],
        ];
    }
}
