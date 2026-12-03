<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Program Structure Depth, API_CONTRACTS.md §2 — same body shape as create, all fields optional. programId/code are not re-editable (identity-defining, same convention as elsewhere in this codebase). */
class UpdateCohortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'startDate' => ['sometimes', 'date'],
            'endDate' => ['sometimes', 'date'],
            'examWindowStart' => ['sometimes', 'nullable', 'date'],
            'examWindowEnd' => ['sometimes', 'nullable', 'date'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
