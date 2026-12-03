<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve / change to UTME / reject a direct-entry or transfer applicant (2026-11-28). */
class EntryVerificationDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'levelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
