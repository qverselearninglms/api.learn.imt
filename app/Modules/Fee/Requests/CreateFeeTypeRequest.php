<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class CreateFeeTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'category' => ['required', 'in:APPLICATION,ACCEPTANCE,TUITION,HOSTEL,CLEARANCE,REGISTRATION,OTHER'],
            'amount' => ['required', 'numeric', 'min:0'],
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            'levelId' => ['nullable', 'integer', 'exists:levels,id'],
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'studentType' => ['nullable', 'in:NEW,RETURNING,ALL'],
            'isMandatory' => ['nullable', 'boolean'],
            'allowInstallments' => ['nullable', 'boolean'],
            'defaultDueDate' => ['nullable', 'date'],
            'isRecurring' => ['nullable', 'boolean'],
            'credoServiceCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $category = $this->input('category');

            // fee_workflow.md §1 Step 1: session-bound categories require a session.
            if (in_array($category, ['TUITION', 'HOSTEL', 'CLEARANCE'], true) && empty($this->input('sessionId'))) {
                $validator->errors()->add('sessionId', 'sessionId is required for TUITION, HOSTEL, and CLEARANCE fee types.');
            }

            // A12 — when both programId and majorProgramId are given, the
            // client-sent majorProgramId must match the program's own
            // major program rather than being trusted blindly.
            if ($this->filled('programId') && $this->filled('majorProgramId')) {
                $program = \App\Models\Academic\Program::find($this->input('programId'));
                if ($program !== null && (int) $program->major_program_id !== (int) $this->input('majorProgramId')) {
                    $validator->errors()->add('majorProgramId', 'majorProgramId does not match the major program of the given programId.');
                }
            }
        });
    }
}
