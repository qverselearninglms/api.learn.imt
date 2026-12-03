<?php

namespace App\Modules\Admission\Requests;

use App\Modules\Admission\Services\AdmissionSequenceRuleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A24, API_CONTRACTS.md §2 — PATCH /admissions/config/sequence-rules. Upsert semantics. */
class SetSequenceRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'ruleCode' => ['required', 'string', Rule::in(AdmissionSequenceRuleService::RULE_CODES)],
            'enabled' => ['required', 'boolean'],
        ];
    }
}
