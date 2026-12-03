<?php

namespace App\Modules\Course\Requests;

use App\Modules\Course\Services\CourseLecturerService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /courses/lecturer-assignments/{id} (2026-11-27). */
class UpdateCourseLecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in(CourseLecturerService::ROLES)],
        ];
    }
}
