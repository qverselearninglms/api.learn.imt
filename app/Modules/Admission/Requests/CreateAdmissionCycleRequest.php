<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAdmissionCycleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'integer', 'exists:academic_sessions,id'],
            'applicationStartDate' => ['required', 'date'],
            'applicationEndDate' => ['nullable', 'date', 'after:applicationStartDate'],
            'lateApplicationAllowed' => ['sometimes', 'boolean'],
            'lateApplicationFee' => ['required_if:lateApplicationAllowed,true', 'nullable', 'numeric', 'min:0'],
            'maxApplications' => ['sometimes', 'integer', 'min:0'],
            'requireDocuments' => ['sometimes', 'boolean'],
            'requiredDocuments' => ['sometimes', 'nullable', 'array'],
            'requiredDocuments.*' => ['string'],
            'notificationEmail' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'instructions' => ['sometimes', 'nullable', 'string'],
        ];
    }
}
