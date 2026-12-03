<?php

namespace App\Modules\Course\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateClassScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lecturerId' => ['required', 'integer', 'exists:lecturers,id'],
            'dayOfWeek' => ['required', 'string', 'max:10'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i', 'after:startTime'],
            'venue' => ['required', 'string', 'max:100'],
            'classType' => ['required', 'string', 'max:20'],
        ];
    }
}
