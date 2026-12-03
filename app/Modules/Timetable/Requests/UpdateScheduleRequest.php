<?php

namespace App\Modules\Timetable\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'offeringId' => ['sometimes', 'integer', 'exists:course_offerings,id'],
            'lecturerId' => ['sometimes', 'integer', 'exists:lecturers,id'],
            'dayOfWeek' => ['sometimes', 'in:MONDAY,TUESDAY,WEDNESDAY,THURSDAY,FRIDAY,SATURDAY,SUNDAY'],
            'startTime' => ['sometimes', 'date_format:H:i'],
            'endTime' => ['sometimes', 'date_format:H:i'],
            'venue' => ['sometimes', 'string', 'max:100'],
            'classType' => ['sometimes', 'in:LECTURE,LAB,TUTORIAL,SEMINAR'],
        ];
    }
}
