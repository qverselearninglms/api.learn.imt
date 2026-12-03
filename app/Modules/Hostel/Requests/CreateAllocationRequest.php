<?php

namespace App\Modules\Hostel\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAllocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentId' => ['required', 'integer', 'exists:students,id'],
            'roomId' => ['required', 'integer', 'exists:hostel_rooms,id'],
            'sessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
