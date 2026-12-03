<?php

namespace App\Modules\MoodleSync\Requests;

use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * api-v2.md §"Moodle Category Sync" — POST /moodle-sync/categories/{id}/resolve.
 * Two mutually-exclusive shapes: link this row to an existing entity, or
 * fix the placeholder unit's own type/parent in place.
 */
class ResolveCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'linkedEntity' => ['sometimes', 'array'],
            // A18 (2026-09-15) — 'major_program' added so a Moodle category
            // that's itself a major-program root can resolve directly onto
            // the MajorProgram table, not just faculty/department/program.
            'linkedEntity.type' => ['required_with:linkedEntity', 'in:faculty,department,program,level,semester,major_program'],
            // Either link to an existing entity (id) or — new 2026-10-09 —
            // create one and link it in the same call (create), so a single
            // category can be fixed without the bulk auto-map flow. Only
            // faculty/department/program can be created this way; the new
            // entity's faculty/department come from the category's already-
            // mapped Moodle parent. code is generated when omitted.
            'linkedEntity.id' => ['required_without:linkedEntity.create', 'prohibits:linkedEntity.create', 'integer'],
            'linkedEntity.create' => ['sometimes', 'array'],
            'linkedEntity.create.name' => ['required_with:linkedEntity.create', 'string', 'max:200'],
            'linkedEntity.create.code' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/'],
            'linkedEntity.create.programCategory' => ['sometimes', Rule::in(Program::CATEGORIES)],
            'linkedEntity.create.degreeType' => ['sometimes', 'string', 'max:30'],
            'linkedEntity.create.durationYears' => ['sometimes', 'integer', 'between:1,10'],
            'linkedEntity.create.minCreditUnits' => ['sometimes', 'integer', 'min:0'],
            'typeCode' => ['sometimes', 'string', 'exists:academic_unit_types,code'],
            'parentId' => ['nullable', 'integer', 'exists:academic_units,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if (!$this->has('linkedEntity') && !$this->has('typeCode')) {
                $v->errors()->add('resolution', 'Provide either linkedEntity or typeCode.');
            }
            if ($this->has('linkedEntity.create')) {
                $type = $this->input('linkedEntity.type');
                if (! in_array($type, ['faculty', 'department', 'program'], true)) {
                    $v->errors()->add('linkedEntity.create', 'Only a faculty, department or program can be created here.');
                }
                if ($type === 'program') {
                    foreach (['programCategory', 'degreeType', 'durationYears', 'minCreditUnits'] as $field) {
                        if (! $this->has("linkedEntity.create.$field")) {
                            $v->errors()->add("linkedEntity.create.$field", "Creating a program needs $field.");
                        }
                    }
                }
                if ($type !== 'program' && $this->filled('linkedEntity.create.code') && strlen((string) $this->input('linkedEntity.create.code')) > 10) {
                    $v->errors()->add('linkedEntity.create.code', 'Faculty and department codes are at most 10 characters.');
                }
            }
        });
    }
}
