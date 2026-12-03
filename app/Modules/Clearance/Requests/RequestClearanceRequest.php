<?php

namespace App\Modules\Clearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RequestClearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentId' => ['required', 'integer', 'exists:students,id'],
            'clearanceTypeId' => ['required', 'integer', 'exists:clearance_types,id'],
        ];
    }
}
