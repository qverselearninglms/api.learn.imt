<?php

namespace App\Modules\Admission\Requests;

use App\Models\Academic\MajorProgram;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A16, "Backend Work Still Needed" (2026-09-15) — MAJOR_PROGRAM_CHOICE
 * stage, one tier above SubmitProgramChoiceRequest.
 */
class SubmitMajorProgramChoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'majorProgramId' => ['required', 'integer'],
        ];
    }

    /**
     * Both the unknown-id and inactive-id cases carry the same
     * INVALID_MAJOR_PROGRAM prefix (rather than the default `exists` rule's
     * generic message for the unknown case), matching this codebase's
     * message-prefixed-error-code convention.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (! $this->filled('majorProgramId')) {
                return;
            }

            $majorProgram = MajorProgram::find($this->input('majorProgramId'));
            if ($majorProgram === null) {
                $validator->errors()->add('majorProgramId', 'INVALID_MAJOR_PROGRAM: No major program with this id exists.');
            } elseif (! $majorProgram->is_active) {
                $validator->errors()->add('majorProgramId', 'INVALID_MAJOR_PROGRAM: This major program is not active.');
            }
        });
    }
}
