<?php

namespace App\Modules\Timetable\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** API_CONTRACTS.md §2 — also accepts {"status": ...} as a status-only update, no separate transition endpoint for a 4-state enum this simple. */
class UpdateExamScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'venueId' => ['sometimes', 'integer', 'exists:venues,id'],
            'examDate' => ['sometimes', 'date'],
            'startTime' => ['sometimes', 'date_format:H:i'],
            'endTime' => ['sometimes', 'date_format:H:i'],
            'examType' => ['sometimes', 'in:REGULAR,MAKEUP,RESIT'],
            'status' => ['sometimes', 'in:SCHEDULED,ONGOING,COMPLETED,CANCELLED'],
            'invigilatorIds' => ['sometimes', 'array'],
            'invigilatorIds.*' => ['integer', 'exists:users,id'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
