<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateClassScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lecturerId' => ['sometimes', 'integer', 'exists:lecturers,id'],
            'dayOfWeek' => ['sometimes', 'string', 'max:10'],
            'startTime' => ['sometimes', 'date_format:H:i'],
            'endTime' => ['sometimes', 'date_format:H:i', 'after:startTime'],
            'venue' => ['sometimes', 'string', 'max:100'],
            'classType' => ['sometimes', 'string', 'max:20'],
        ];
    }
}
