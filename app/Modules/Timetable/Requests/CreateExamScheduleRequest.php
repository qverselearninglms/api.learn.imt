<?php

namespace App\Modules\Timetable\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateExamScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'courseOfferingId' => ['required', 'integer', 'exists:course_offerings,id'],
            'venueId' => ['required', 'integer', 'exists:venues,id'],
            'examDate' => ['required', 'date'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i'],
            'examType' => ['sometimes', 'in:REGULAR,MAKEUP,RESIT'],
            'invigilatorIds' => ['sometimes', 'array'],
            'invigilatorIds.*' => ['integer', 'exists:users,id'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
