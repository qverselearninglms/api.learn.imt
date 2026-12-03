<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admissions/applications/bulk-review — no DTO shown in admission_README.md.
 * Inferred shape: apply one status decision to a batch of applications, mirroring
 * ReviewApplicationDto's fields (status, reviewComments) plus the target id list.
 */
class BulkReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'applicationIds' => ['required', 'array', 'min:1'],
            'applicationIds.*' => ['integer', 'exists:admission_applications,id'],
            'status' => ['required', 'in:approved,denied'],
            'denial_reason' => ['required_if:status,denied', 'nullable', 'string'],
        ];
    }
}
