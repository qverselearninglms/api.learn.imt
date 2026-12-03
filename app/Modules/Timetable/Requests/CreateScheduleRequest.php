<?php

namespace App\Modules\Timetable\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'offeringId' => ['required', 'integer', 'exists:course_offerings,id'],
            'lecturerId' => ['required', 'integer', 'exists:lecturers,id'],
            'dayOfWeek' => ['required', 'in:MONDAY,TUESDAY,WEDNESDAY,THURSDAY,FRIDAY,SATURDAY,SUNDAY'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i'],
            'venue' => ['required', 'string', 'max:100'],
            'classType' => ['required', 'in:LECTURE,LAB,TUTORIAL,SEMINAR'],
        ];
    }
}
