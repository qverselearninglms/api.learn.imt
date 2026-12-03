<?php

namespace App\Modules\Admission\Requests;

use App\Models\Academic\Program;
use App\Modules\Admission\Services\StageTypeCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * group/key are immutable after creation — key is what the frontend's
 * known step components map onto.
 *
 * programCategory/programId WERE also treated as immutable here — see
 * BACKEND_WORK_STILL_NEEDED (2026-09-14) B2: an admin had no way to
 * re-scope a step without deleting and recreating it. Now settable on
 * PATCH too, still enforcing the same (group, key, programCategory,
 * programId, majorProgramId — A22 added the third scope axis 2026-09-15)
 * uniqueness the DB index requires — the unique() rule below has to be
 * evaluated against the row's own (immutable) group/key rather than
 * anything in this request's payload.
 */
class UpdateAdmissionStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        /** @var \App\Models\Admission\AdmissionStepDefinition $step */
        $step = $this->route('step');

        return [
            'order' => ['sometimes', 'integer', 'min:1'],
            'label' => ['sometimes', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'isRequired' => ['sometimes', 'boolean'],
            'isActive' => ['sometimes', 'boolean'],
            'programCategory' => [
                'sometimes', 'nullable', 'string',
                Rule::in(Program::CATEGORIES),
            ],
            'programId' => ['sometimes', 'nullable', 'integer', 'exists:programs,id'],
            // A22 — see CreateAdmissionStepRequest.
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            // Dynamic Admission, API_CONTRACTS.md §2.1 — type itself is
            // immutable (checked below, 422 STAGE_TYPE_IMMUTABLE); config
            // is a full replacement when sent, validated against the
            // row's own (unchangeable) type.
            'config' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            /** @var \App\Models\Admission\AdmissionStepDefinition $step */
            $step = $this->route('step');

            if ($this->has('type')) {
                throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'STAGE_TYPE_IMMUTABLE: type cannot be changed after creation.');
            }

            if ($this->has('config') && $step->stage_type !== null) {
                $errors = StageTypeCatalog::validateConfig($step->stage_type, (array) $this->input('config', []));
                foreach ($errors as $error) {
                    $validator->errors()->add('config', $error);
                }
            }

            if (! $this->hasAny(['programCategory', 'programId', 'majorProgramId'])) {
                return;
            }

            /** @var \App\Models\Admission\AdmissionStepDefinition $step */
            $step = $this->route('step');
            $newCategory = $this->has('programCategory') ? $this->input('programCategory') : $step->program_category;
            $newProgramId = $this->has('programId') ? $this->input('programId') : $step->program_id;
            $newMajorProgramId = $this->has('majorProgramId') ? $this->input('majorProgramId') : $step->major_program_id;

            $exists = \App\Models\Admission\AdmissionStepDefinition::query()
                ->where('group', $step->group)
                ->where('step_key', $step->step_key)
                ->where('id', '!=', $step->id)
                ->where(fn($q) => $newCategory !== null ? $q->where('program_category', $newCategory) : $q->whereNull('program_category'))
                ->where(fn($q) => $newProgramId !== null ? $q->where('program_id', $newProgramId) : $q->whereNull('program_id'))
                ->where(fn($q) => $newMajorProgramId !== null ? $q->where('major_program_id', $newMajorProgramId) : $q->whereNull('major_program_id'))
                ->exists();

            if ($exists) {
                $validator->errors()->add('programCategory', 'A step with this group/key already exists for that program scope.');
            }
        });
    }
}
