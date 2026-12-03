<?php

namespace App\Modules\Demographics\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * countryId is deliberately not accepted here — demographics_workflow.md
 * §3: "Update any field except countryId" (create a new row instead of
 * reparenting a state to a different country).
 */
class UpdateStateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $state = $this->route('state');

        return [
            'name' => [
                'sometimes', 'string', 'max:100',
                Rule::unique('states', 'name')->where(fn($query) => $query->where('country_id', $state->country_id))->ignore($state?->id),
            ],
            'code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'isActive' => ['sometimes', 'boolean'],
        ];
    }
}
