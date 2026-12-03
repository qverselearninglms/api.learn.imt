<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /courses/groups/{id} (2026-11-28). */
class UpdateCourseGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'code' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'requiredForDirectEntry' => ['sometimes', 'boolean'],
            'requiredFromSessionId' => ['sometimes', 'nullable', 'integer', 'exists:academic_sessions,id'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
