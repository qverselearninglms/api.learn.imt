<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /courses/groups (2026-11-28). */
class CreateCourseGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'moodleCategoryId' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:course_groups,code'],
            'requiredForDirectEntry' => ['sometimes', 'boolean'],
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
        ];
    }
}
