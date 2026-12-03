<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PUT /courses/groups/{id}/categories/{moodleCategoryId} (2026-11-28). */
class SetCourseGroupCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'levelId' => ['present', 'nullable', 'integer', 'exists:levels,id'],
            'termNumber' => ['present', 'nullable', 'integer', 'between:1,3'],
        ];
    }
}
