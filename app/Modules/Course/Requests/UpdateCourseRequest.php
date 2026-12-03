<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $courseId = $this->route('course')?->id;

        return [
            'code' => ['sometimes', 'string', 'max:15', Rule::unique('courses', 'code')->ignore($courseId)],
            'title' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string'],
            'creditUnits' => ['sometimes', 'integer', 'min:1'],
            'courseType' => ['sometimes', 'in:GENERAL,FACULTY,DEPARTMENTAL,ELECTIVE'],
            'levelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            'owningDepartmentId' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'curriculumSemester' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'syllabus' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
