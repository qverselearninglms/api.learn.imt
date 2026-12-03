<?php

namespace App\Modules\Academic\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateMajorProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'unique:major_programs,code'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            // B25/brief item 9 — SEMESTER (default) or SESSION.
            'termStructure' => ['sometimes', 'in:SEMESTER,SESSION'],
        ];
    }
}
