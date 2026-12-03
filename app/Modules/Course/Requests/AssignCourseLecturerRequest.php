<?php

namespace App\Modules\Course\Requests;

use App\Modules\Course\Services\CourseLecturerService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /courses/lecturer-assignments (2026-11-27). */
class AssignCourseLecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'courseId' => ['required', 'integer', 'exists:courses,id'],
            'lecturerId' => ['required', 'integer', 'exists:lecturers,id'],
            'role' => ['sometimes', 'string', Rule::in(CourseLecturerService::ROLES)],
        ];
    }
}
