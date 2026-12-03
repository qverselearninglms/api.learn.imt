<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignProgramCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['programId' => $this->route('programId')]);
    }

    public function rules(): array
    {
        return [
            'programId' => ['required', 'integer', 'exists:programs,id'],
            'courseId' => ['required', 'integer', 'exists:courses,id'],
            'isRequired' => ['required', 'boolean'],
        ];
    }
}
