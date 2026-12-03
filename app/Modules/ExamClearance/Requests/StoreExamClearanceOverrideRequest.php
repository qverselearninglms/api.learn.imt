<?php

namespace App\Modules\ExamClearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /exam-clearance/overrides — API_CONTRACTS.md §6. Permission + scope are checked in the controller. */
class StoreExamClearanceOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
