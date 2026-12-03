<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'roomNumber' => ['required', 'string', 'max:10'],
            'floor' => ['required', 'integer', 'min:0'],
            'capacity' => ['required', 'integer', 'min:1'],
            'roomType' => ['required', 'string', 'max:20'],
        ];
    }
}
