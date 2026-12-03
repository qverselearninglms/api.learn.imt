<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /users/students/placement/import (2026-11-26) */
class ImportPlacementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:5120'],
            'apply' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:400'],
        ];
    }
}
