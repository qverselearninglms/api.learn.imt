<?php

namespace App\Modules\Fee\Requests;

use App\Models\Academic\Program;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFeeTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string'],
            'category' => ['sometimes', 'in:APPLICATION,ACCEPTANCE,TUITION,HOSTEL,CLEARANCE,REGISTRATION,OTHER'],
            'amount' => ['sometimes', 'numeric', 'min:0'],
            'sessionId' => ['sometimes', 'nullable', 'integer', 'exists:academic_sessions,id'],
            'programId' => ['sometimes', 'nullable', 'integer', 'exists:programs,id'],
            'levelId' => ['sometimes', 'nullable', 'integer', 'exists:levels,id'],
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            'studentType' => ['sometimes', 'in:NEW,RETURNING,ALL'],
            'isMandatory' => ['sometimes', 'boolean'],
            'allowInstallments' => ['sometimes', 'boolean'],
            'defaultDueDate' => ['sometimes', 'nullable', 'date'],
            'isRecurring' => ['sometimes', 'boolean'],
            'credoServiceCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // A12 — same cross-check as create, against whichever of the two
            // ends up effective post-update (incoming value if sent, else
            // the fee type's current value).
            if (!$this->filled('programId') && !$this->filled('majorProgramId')) {
                return;
            }

            $feeType = $this->route('feeType') ?? $this->route('fee_type');
            $effectiveProgramId = $this->filled('programId') ? $this->input('programId') : $feeType?->program_id;
            $effectiveMajorProgramId = $this->filled('majorProgramId') ? $this->input('majorProgramId') : $feeType?->major_program_id;

            if ($effectiveProgramId === null || $effectiveMajorProgramId === null) {
                return;
            }

            $program = Program::find($effectiveProgramId);
            if ($program !== null && (int) $program->major_program_id !== (int) $effectiveMajorProgramId) {
                $validator->errors()->add('majorProgramId', 'majorProgramId does not match the major program of the given programId.');
            }
        });
    }
}
