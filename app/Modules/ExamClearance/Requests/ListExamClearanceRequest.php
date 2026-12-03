<?php

namespace App\Modules\ExamClearance\Requests;

use App\Modules\ExamClearance\Support\ClearanceRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /exam-clearance and /exam-clearance/export filters — API_CONTRACTS.md §6. */
class ListExamClearanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Optional only when major_program_id is given: then that major program's active semester.
            'semester_id' => ['required_without:major_program_id', 'nullable', 'integer', 'exists:semesters,id'],
            'major_program_id' => ['nullable', 'integer', 'exists:major_programs,id'],
            'status' => ['nullable', Rule::in(ClearanceRule::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
            'course_offering_id' => ['nullable', 'integer', 'exists:course_offerings,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
