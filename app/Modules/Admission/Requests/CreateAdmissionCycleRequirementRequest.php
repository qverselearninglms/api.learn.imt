<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAdmissionCycleRequirementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'programId' => ['nullable', 'integer', 'exists:programs,id'], // omit/null = applies to every program in the cycle
            'minAge' => ['sometimes', 'integer', 'min:0'],
            'maxAge' => ['sometimes', 'integer', 'min:0'],
            'minCredits' => ['sometimes', 'integer', 'min:0'],
            'requiredSubjects' => ['sometimes', 'nullable', 'array'],
            'requiredSubjects.*' => ['string'],
            'description' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
