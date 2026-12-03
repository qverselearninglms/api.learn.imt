<?php

namespace App\Modules\Academic\Requests;

use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $programId = $this->route('program')?->id;

        return [
            // Multi-Structure Portal restructure — nullable now (a program
            // anchored under a pure AcademicUnit node instead of a real
            // Department, e.g. a secondary-school Stream).
            'departmentId' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'name' => ['sometimes', 'string', 'max:200'],
            'code' => ['sometimes', 'string', 'max:20', Rule::unique('programs', 'code')->ignore($programId)],
            'degreeType' => ['sometimes', 'string', 'max:30'],
            'durationYears' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'description' => ['sometimes', 'nullable', 'string'],
            'admissionRequirements' => ['sometimes', 'nullable', 'string'],
            'minCreditUnits' => ['sometimes', 'integer', 'min:1'],
            'programCategory' => ['sometimes', Rule::in(Program::CATEGORIES)],
            'parentAcademicUnitId' => ['sometimes', 'nullable', 'integer', 'exists:academic_units,id'],
            'gradingSchemeId' => ['sometimes', 'nullable', 'integer', 'exists:grading_schemes,id'],
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            'entryLevelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            'directEntryLevelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            // TRIPLE_AUDIT_2026-09-13.md §2 "Reactivation" — see
            // UpdateFacultyRequest's identical note.
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
