<?php

namespace App\Modules\Result\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'studentId' => ['required', 'integer', 'exists:students,id'],
            'courseId' => ['required', 'integer', 'exists:courses,id'],
            'semesterId' => ['required', 'integer', 'exists:semesters,id'],
            'caScore' => ['nullable', 'numeric', 'min:0', 'max:40'],
            'examScore' => ['nullable', 'numeric', 'min:0', 'max:60'],
        ];
    }
}
