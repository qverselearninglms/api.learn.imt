<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:15', 'unique:courses,code'],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string'],
            'creditUnits' => ['required', 'integer', 'min:1'],
            'courseType' => ['required', 'in:GENERAL,FACULTY,DEPARTMENTAL,ELECTIVE'],
            // Program Structure Depth, API_CONTRACTS.md §3 — null for a
            // course that will only ever be attached to a FOUNDATIONAL or
            // CERTIFICATE program (neither has a Level concept).
            'levelId' => ['nullable', 'integer', 'exists:levels,id'],
            'owningDepartmentId' => ['nullable', 'integer', 'exists:departments,id'],
            'curriculumSemester' => ['sometimes', 'nullable', 'integer', 'in:1,2'],
            'syllabus' => ['nullable', 'string'],
        ];
    }
}
