<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListDriftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:OPEN,RESOLVED,DISMISSED'],
            'kind' => ['nullable', 'in:MISSING_IN_MOODLE,ONLY_IN_MOODLE'],
            'moodleCourseId' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
