<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * admission_README.md addendum §3: officer UI has a single Approve/Deny
 * action, no separate "start review" step — payload renamed reviewComments
 * -> denial_reason, required only when denying.
 */
class ReviewApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'in:approved,denied'],
            'denial_reason' => ['required_if:status,denied', 'nullable', 'string'],
        ];
    }
}
