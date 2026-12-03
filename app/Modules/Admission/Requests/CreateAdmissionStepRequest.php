<?php

namespace App\Modules\Admission\Requests;

use App\Models\Academic\Program;
use App\Modules\Admission\Services\StageTypeCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateAdmissionStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'group' => ['required', 'string', Rule::in(['PROCESS', 'FORM'])],
            'key' => [
                'required', 'string', 'max:60', 'alpha_dash',
                Rule::unique('admission_step_definitions', 'step_key')
                    ->where('group', $this->input('group'))
                    ->where(fn($q) => $this->filled('programCategory') ? $q->where('program_category', $this->input('programCategory')) : $q->whereNull('program_category'))
                    ->where(fn($q) => $this->filled('programId') ? $q->where('program_id', $this->input('programId')) : $q->whereNull('program_id'))
                    ->where(fn($q) => $this->filled('majorProgramId') ? $q->where('major_program_id', $this->input('majorProgramId')) : $q->whereNull('major_program_id')),
            ],
            'order' => ['required', 'integer', 'min:1'],
            'label' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'icon' => ['nullable', 'string', 'max:50'],
            'isRequired' => ['sometimes', 'boolean'],
            'isActive' => ['sometimes', 'boolean'],
            // Null/omitted = institution-wide default. Immutable after
            // creation (same precedent as group/key — see
            // UpdateAdmissionStepRequest's docblock) since these two
            // columns are part of what identifies a row, same as key.
            'programCategory' => ['nullable', 'string', Rule::in(Program::CATEGORIES)],
            'programId' => ['nullable', 'integer', 'exists:programs,id'],
            // A22 — third, orthogonal scope axis alongside programCategory/
            // programId. Settable on PATCH too (see UpdateAdmissionStepRequest),
            // same re-scoping-without-recreate capability B2 gave the other two.
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            // Dynamic Admission, API_CONTRACTS.md §2.1 — required for
            // PROCESS, must be absent/null for FORM (FORM rows are just
            // form pages, no behaviour type of their own). Immutable
            // after creation, same as group/key.
            'type' => ['required_if:group,PROCESS', 'nullable', 'string', Rule::in(StageTypeCatalog::TYPES)],
            'config' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->input('group') === 'FORM' && $this->filled('type')) {
                $validator->errors()->add('type', 'FORM steps do not have a type.');

                return;
            }
            if ($this->input('group') !== 'PROCESS' || ! $this->filled('type')) {
                return;
            }

            $errors = StageTypeCatalog::validateConfig((string) $this->input('type'), (array) $this->input('config', []));
            foreach ($errors as $error) {
                $validator->errors()->add('config', $error);
            }
        });
    }
}
