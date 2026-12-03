<?php

namespace App\Modules\Course\Requests;

use App\Models\Academic\AcademicSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateCourseOfferingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'courseId' => ['required', 'integer', 'exists:courses,id'],
            'academicSessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            // B25/brief item 9 — a SESSION-structured major program (Certificate,
            // Foundational) has no semesters at all; its offerings tie to the
            // session directly. semesterId stays required for every SEMESTER
            // major program, exactly as before.
            'semesterId' => [Rule::requiredIf(fn () => ! $this->academicSessionIsSessionOnly()), 'nullable', 'integer', 'exists:semesters,id'],
            'maxCapacity' => ['nullable', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:PLANNED,OPEN,CLOSED,CANCELLED'],
        ];
    }

    private function academicSessionIsSessionOnly(): bool
    {
        $sessionId = $this->input('academicSessionId');
        if (! is_numeric($sessionId)) {
            return false;
        }

        return AcademicSession::query()->whereKey($sessionId)->whereHas('majorProgram', fn ($q) => $q->where('term_structure', 'SESSION'))->exists();
    }
}
