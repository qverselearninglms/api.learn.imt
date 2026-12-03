<?php

namespace App\Modules\ExamClearance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /exam-clearance/lms-sync — API_CONTRACTS.md §6. */
class ExamClearanceLmsSyncRequest extends FormRequest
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
        ];
    }
}
