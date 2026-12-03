<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PushBulkCoursesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'offeringIds' => ['required', 'array', 'min:1'],
            'offeringIds.*' => ['integer', 'exists:course_offerings,id'],
        ];
    }
}
