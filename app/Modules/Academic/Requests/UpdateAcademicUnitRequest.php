<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** typeCode and linkedEntity are immutable after creation — delete and recreate if the type was wrong. */
class UpdateAcademicUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'sortOrder' => ['sometimes', 'integer'],
            'parentId' => ['sometimes', 'nullable', 'integer', 'exists:academic_units,id'],
        ];
    }
}
