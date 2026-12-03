<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkCreateRoomsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'rooms' => ['required', 'array', 'min:1'],
            'rooms.*.roomNumber' => ['required', 'string', 'max:10'],
            'rooms.*.floor' => ['required', 'integer', 'min:0'],
            'rooms.*.capacity' => ['required', 'integer', 'min:1'],
            'rooms.*.roomType' => ['required', 'string', 'max:20'],
        ];
    }
}
