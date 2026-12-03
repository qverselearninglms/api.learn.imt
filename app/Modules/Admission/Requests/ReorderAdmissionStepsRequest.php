<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Body: { group: "PROCESS"|"FORM", orderedIds: [3, 1, 4, 2] } — array
 * position becomes the new stepOrder (1-indexed), scoped to that group
 * only. Each id must actually belong to the given group — otherwise a
 * caller could silently reorder rows out of their group's sequence.
 */
class ReorderAdmissionStepsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'group' => ['required', 'string', Rule::in(['PROCESS', 'FORM'])],
            'orderedIds' => ['required', 'array', 'min:1'],
            'orderedIds.*' => [
                'integer', 'distinct',
                Rule::exists('admission_step_definitions', 'id')->where('group', $this->input('group')),
            ],
        ];
    }
}
