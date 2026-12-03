<?php

namespace App\Modules\ExamClearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /exam-clearance/lms-activities/restrict — API_CONTRACTS.md §7. */
class RestrictExamClearanceLmsActivitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'offering_id' => ['required', 'integer', 'exists:course_offerings,id'],
            'cmids' => ['required', 'array', 'min:1', 'max:100'],
            'cmids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'restrict' => ['required', 'boolean'],
        ];
    }
}
