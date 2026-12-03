<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'departmentId' => ['nullable', 'integer', 'exists:departments,id'],
            'isActive' => ['nullable', 'boolean'],
            // Major-Program Scoping, added 2026-09-22 (per-endpoint
            // inventory A36 — previously not accepted at all).
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
