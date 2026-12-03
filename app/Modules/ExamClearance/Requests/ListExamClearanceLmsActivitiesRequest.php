<?php

namespace App\Modules\ExamClearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** GET /exam-clearance/lms-activities — API_CONTRACTS.md §7. */
class ListExamClearanceLmsActivitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'major_program_id' => ['nullable', 'integer', 'exists:major_programs,id'],
            'offering_id' => ['nullable', 'integer'],
        ];
    }
}
