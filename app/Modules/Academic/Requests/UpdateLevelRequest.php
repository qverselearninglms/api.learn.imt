<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /academic/levels/{level} — partial update. Name and number stay unique
 * across levels (the number drives promotion order: "next level" is the next
 * higher numeric value, so two levels can never share one).
 */
class UpdateLevelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $levelId = $this->route('level')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:20', Rule::unique('levels', 'name')->ignore($levelId)],
            'numericValue' => ['sometimes', 'required', 'integer', 'min:1', Rule::unique('levels', 'numeric_value')->ignore($levelId)],
        ];
    }

    public function messages(): array
    {
        return [
            'name.unique' => 'Another level already has this name.',
            'numericValue.unique' => 'Another level already uses this number.',
        ];
    }
}
