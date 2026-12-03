<?php

namespace App\Modules\MoodleSync\Requests;

use App\Models\Academic\Program;
use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /moodle-sync/categories/auto-map/apply — category auto-map (2026-10-09).
 *
 * `overrides` are the admin's corrections from the review screen, one per
 * category (by moodleId). `skip: true` leaves a category unmapped. Any other
 * field forces the category to apply (confidence treated as 100) with that
 * value replacing the suggestion: typeCode, name, code, and the type's own
 * detail — levelId (LEVEL), termNumber (SEMESTER), or the program defaults
 * (PROGRAM).
 */
class AutoMapApplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'previewId' => ['required', 'uuid'],
            'overrides' => ['sometimes', 'array'],
            'overrides.*.moodleId' => ['required', 'integer', 'distinct'],
            'overrides.*.skip' => ['sometimes', 'boolean'],
            'overrides.*.typeCode' => ['sometimes', Rule::in(StructureProfile::TYPE_ORDER)],
            'overrides.*.name' => ['sometimes', 'string', 'max:200'],
            'overrides.*.code' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/'],
            'overrides.*.levelId' => ['sometimes', 'integer', 'exists:levels,id'],
            'overrides.*.termNumber' => ['sometimes', 'integer', 'between:1,3'],
            'overrides.*.programCategory' => ['sometimes', Rule::in(Program::CATEGORIES)],
            'overrides.*.degreeType' => ['sometimes', 'string', 'max:30'],
            'overrides.*.durationYears' => ['sometimes', 'integer', 'between:1,10'],
            'overrides.*.minCreditUnits' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
