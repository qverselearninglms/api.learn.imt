<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * stateId is deliberately not accepted here — demographics_workflow.md §3:
 * "Update any field except stateId" (create a new row instead of
 * reparenting an LGA to a different state).
 */
class UpdateLocalGovernmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $lga = $this->route('localGovernment');

        return [
            'name' => [
                'sometimes', 'string', 'max:100',
                Rule::unique('local_governments', 'name')->where(fn($query) => $query->where('state_id', $lga->state_id))->ignore($lga?->id),
            ],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
