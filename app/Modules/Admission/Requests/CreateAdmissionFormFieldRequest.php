<?php

namespace App\Modules\Admission\Requests;

use App\Models\Admission\AdmissionFormField;
use App\Modules\Admission\Services\OptionsSourceResolver;
use App\Modules\Admission\Services\SystemFieldCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CreateAdmissionFormFieldRequest extends FormRequest
{
    private const TYPES = ['TEXT', 'TEXTAREA', 'EMAIL', 'PHONE', 'NUMBER', 'DATE', 'SELECT', 'MULTISELECT', 'FILE', 'REPEATING_GROUP', 'BOOLEAN', 'RADIO', 'YEAR'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'key' => [
                'required', 'string', 'max:100', 'alpha_dash',
                // $this->route('step') is the already-bound AdmissionStepDefinition
                // (SubstituteBindings runs before FormRequest validation).
                Rule::unique('admission_form_fields', 'key')->where('admission_step_definition_id', optional($this->route('step'))->id),
            ],
            'label' => ['required', 'string', 'max:200'],
            'type' => ['required', 'string', Rule::in(self::TYPES)],
            'order' => ['required', 'integer', 'min:1'],
            'isRequired' => ['sometimes', 'boolean'],
            'helpText' => ['nullable', 'string'],
            'placeholder' => ['nullable', 'string', 'max:200'],
            'width' => ['sometimes', 'string', Rule::in(['FULL', 'HALF'])],
            'defaultValue' => ['nullable'],
            'options' => ['nullable', 'array'],
            'options.*.value' => ['required_with:options', 'string'],
            'options.*.label' => ['required_with:options', 'string'],
            'optionsSource' => ['nullable', 'string', Rule::in(OptionsSourceResolver::SOURCES)],
            'dependsOn' => ['nullable', 'string', 'max:100'],
            'validation' => ['nullable', 'array'],
            'repeatable' => ['sometimes', 'boolean'],
            'isActive' => ['sometimes', 'boolean'],
            // Create-only; immutable after — see UpdateAdmissionFormFieldRequest's docblock.
            'systemKey' => ['nullable', 'string', 'max:100'],
            'visibleWhen' => ['nullable', 'array'],
            'parentFieldId' => ['nullable', 'integer', 'exists:admission_form_fields,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // OPTIONS_REQUIRED — SELECT/MULTISELECT/RADIO need one of
            // options/optionsSource.
            if (in_array($this->input('type'), ['SELECT', 'MULTISELECT', 'RADIO'], true)
                && empty($this->input('options')) && empty($this->input('optionsSource'))) {
                throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'OPTIONS_REQUIRED: SELECT/MULTISELECT/RADIO fields need `options` or `optionsSource`.');
            }

            if ($this->filled('systemKey')) {
                $catalogEntry = SystemFieldCatalog::find($this->input('systemKey'));
                if ($catalogEntry === null) {
                    $validator->errors()->add('systemKey', "Unknown systemKey '{$this->input('systemKey')}'.");

                    return;
                }

                // A23 — scoped to the target step's own (programCategory,
                // programId, majorProgramId) triple, not globally. A
                // major-program-scoped copy of e.g. PERSONAL_INFO needs its
                // own 'dob' field bound to the same systemKey as the
                // institution-default step's — resolveEffective() never
                // shows both versions of a step in the same resolved form
                // at once (the more specific one always REPLACES the
                // default, never merges alongside it), so this can never
                // produce a form with 'dob' asked twice. A genuine same-scope
                // duplicate (two different step keys under the identical
                // scope both binding 'dob') is still caught, since those
                // CAN both resolve into one form together.
                $step = $this->route('step');
                $duplicateExists = AdmissionFormField::query()
                    ->where('system_key', $this->input('systemKey'))
                    ->whereHas('step', function ($q) use ($step) {
                        $q->where('program_category', $step?->program_category)
                            ->where('program_id', $step?->program_id)
                            ->where('major_program_id', $step?->major_program_id);
                    })
                    ->exists();

                if ($duplicateExists) {
                    throw new HttpException(Response::HTTP_CONFLICT, "DUPLICATE_SYSTEM_FIELD: '{$this->input('systemKey')}' is already bound to another field in this scope.");
                }
            }

            // NESTING_TOO_DEEP — a child of a child.
            if ($this->filled('parentFieldId')) {
                $parent = AdmissionFormField::query()->find($this->input('parentFieldId'));
                if ($parent !== null && $parent->parent_field_id !== null) {
                    throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'NESTING_TOO_DEEP: a repeating group field can only be one level deep.');
                }
            }

            // INVALID_FIELD_REFERENCE / INVALID_CONDITION — visibleWhen /
            // dependsOn may only reference a field's key that already
            // exists on this same step (this is the fastest, most useful
            // check available at create time; the fuller "earlier in the
            // resolved form" ordering check happens at submission/
            // resolution time, not here, since step order across scopes
            // isn't fixed until resolveEffective() runs).
            $step = $this->route('step');
            $existingKeys = AdmissionFormField::query()->where('admission_step_definition_id', optional($step)->id)->pluck('key')->all();

            if ($this->filled('dependsOn') && ! in_array($this->input('dependsOn'), $existingKeys, true)) {
                throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "INVALID_FIELD_REFERENCE: dependsOn '{$this->input('dependsOn')}' does not match any field on this step.");
            }

            if ($this->filled('visibleWhen')) {
                $this->validateCondition($this->input('visibleWhen'), $existingKeys);
            }
        });
    }

    private function validateCondition(mixed $condition, array $existingKeys): void
    {
        if (! is_array($condition)) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'INVALID_CONDITION: visibleWhen must be an object.');
        }

        if (isset($condition['all']) || isset($condition['any'])) {
            foreach ($condition['all'] ?? $condition['any'] ?? [] as $sub) {
                $this->validateCondition($sub, $existingKeys);
            }

            return;
        }

        if (empty($condition['field']) || empty($condition['op'])) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'INVALID_CONDITION: visibleWhen needs field and op.');
        }

        if (! in_array($condition['op'], ['equals', 'notEquals', 'in', 'notIn', 'isTrue', 'isFalse', 'isEmpty', 'isNotEmpty'], true)) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "INVALID_CONDITION: unknown op '{$condition['op']}'.");
        }

        if (! in_array($condition['field'], $existingKeys, true)) {
            throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "INVALID_FIELD_REFERENCE: visibleWhen references unknown field '{$condition['field']}'.");
        }
    }
}
