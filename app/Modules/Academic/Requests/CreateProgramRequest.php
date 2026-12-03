<?php

namespace App\Modules\Academic\Requests;

use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Multi-Structure Portal restructure — nullable + required_
            // without: a program with no real Department (e.g. a
            // secondary-school Stream) must instead give
            // parentAcademicUnitId, so at least one of the two is required.
            'departmentId' => ['nullable', 'required_without:parentAcademicUnitId', 'integer', 'exists:departments,id'],
            'parentAcademicUnitId' => ['nullable', 'integer', 'exists:academic_units,id'],
            // Major-Program Scoping, README.md §4.A — nullable during rollout
            // (the doc calls for "required going forward" once the frontend
            // adopts it; kept optional here so existing program-creation
            // flows aren't broken by a field they don't send yet).
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'programCategory' => ['sometimes', Rule::in(Program::CATEGORIES)],
            'gradingSchemeId' => ['nullable', 'integer', 'exists:grading_schemes,id'],
            // Program Structure Depth, README.md §4.D — lowest Level a
            // fresh admission offer can target; null = no restriction.
            'entryLevelId' => ['nullable', 'integer', 'exists:levels,id'],
            'directEntryLevelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            'name' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:20', 'unique:programs,code'],
            'degreeType' => ['required', 'string', 'max:30'],
            'durationYears' => ['required', 'integer', 'min:1', 'max:10'],
            'description' => ['nullable', 'string'],
            'admissionRequirements' => ['nullable', 'string'],
            'minCreditUnits' => ['required', 'integer', 'min:1'],
        ];
    }
}
