<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkEnrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentId' => ['required', 'integer', 'exists:students,id'],
            'offeringIds' => ['required', 'array', 'min:1'],
            'offeringIds.*' => ['integer', 'exists:course_offerings,id'],
            'semesterId' => ['required', 'integer', 'exists:semesters,id'],
        ];
    }
}
