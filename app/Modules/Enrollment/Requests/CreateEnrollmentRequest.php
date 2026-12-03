<?php

namespace App\Modules\Enrollment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentId' => ['required', 'integer', 'exists:students,id'],
            'offeringId' => ['required', 'integer', 'exists:course_offerings,id'],
            'semesterId' => ['required', 'integer', 'exists:semesters,id'],
        ];
    }
}
