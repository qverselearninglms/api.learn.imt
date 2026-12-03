<?php

namespace App\Modules\Academic\Requests;

use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateMajorProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $majorProgramId = $this->route('majorProgram')?->id;

        return [
            'code' => ['sometimes', 'string', 'max:50', Rule::unique('major_programs', 'code')->ignore($majorProgramId)],
            'name' => ['sometimes', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'isActive' => ['sometimes', 'boolean'],
            'termStructure' => ['sometimes', 'in:SEMESTER,SESSION'],
            // Category auto-map (2026-10-09). The Moodle category this major
            // program's tree hangs under, and its structure profile — either a
            // full profile or a named preset (StructureProfile::PRESETS).
            // structureProfile: null clears it.
            'moodleRootCategoryId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'structureProfile' => ['sometimes', 'nullable', 'array'],
            'structureProfilePreset' => ['sometimes', Rule::in(array_keys(StructureProfile::PRESETS))],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($this->has('structureProfile') && $this->has('structureProfilePreset')) {
                $v->errors()->add('structureProfile', 'Send either structureProfile or structureProfilePreset, not both.');
            }
            if (is_array($this->input('structureProfile'))) {
                foreach (StructureProfile::validate($this->input('structureProfile')) as $problem) {
                    $v->errors()->add('structureProfile', $problem);
                }
            }
        });
    }
}
