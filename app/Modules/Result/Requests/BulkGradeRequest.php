<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'courseId' => ['required', 'integer', 'exists:courses,id'],
            'semesterId' => ['required', 'integer', 'exists:semesters,id'],
            'grades' => ['required', 'array', 'min:1'],
            'grades.*.studentId' => ['required', 'integer', 'exists:students,id'],
            'grades.*.caScore' => ['nullable', 'numeric', 'min:0', 'max:40'],
            'grades.*.examScore' => ['nullable', 'numeric', 'min:0', 'max:60'],
        ];
    }
}
