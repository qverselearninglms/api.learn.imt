<?php

namespace App\Modules\Admission\Requests;

use App\Modules\Admission\Services\OptionsSourceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** key/type/systemKey are immutable after creation — key is what submitted answers are stored under; type and systemKey define what the field IS. */
class UpdateAdmissionFormFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'string', 'max:200'],
            'order' => ['sometimes', 'integer', 'min:1'],
            'isRequired' => ['sometimes', 'boolean'],
            'helpText' => ['sometimes', 'nullable', 'string'],
            'placeholder' => ['sometimes', 'nullable', 'string', 'max:200'],
            'width' => ['sometimes', 'string', Rule::in(['FULL', 'HALF'])],
            'defaultValue' => ['sometimes', 'nullable'],
            'options' => ['sometimes', 'nullable', 'array'],
            'options.*.value' => ['required_with:options', 'string'],
            'options.*.label' => ['required_with:options', 'string'],
            'optionsSource' => ['sometimes', 'nullable', 'string', Rule::in(OptionsSourceResolver::SOURCES)],
            'dependsOn' => ['sometimes', 'nullable', 'string', 'max:100'],
            'validation' => ['sometimes', 'nullable', 'array'],
            'repeatable' => ['sometimes', 'boolean'],
            'isActive' => ['sometimes', 'boolean'],
            'visibleWhen' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            /** @var \App\Models\Admission\AdmissionFormField $field */
            $field = $this->route('field');

            if ($this->has('type') || $this->has('systemKey')) {
                throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'SYSTEM_FIELD_LOCKED: type and systemKey are immutable after creation.');
            }

            // SYSTEM_FIELD_LOCKED (409) — a lockedRequired field can't be
            // made optional. The backend needs these answers to exist.
            if ($field->locked_required && $this->has('isRequired') && $this->input('isRequired') === false) {
                throw new HttpException(Response::HTTP_CONFLICT, "SYSTEM_FIELD_LOCKED: '{$field->system_key}' is required and cannot be made optional.");
            }
        });
    }
}
