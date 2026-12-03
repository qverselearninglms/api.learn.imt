<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListLecturersRequest extends FormRequest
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
            'facultyName' => ['nullable', 'string'],
            'departmentName' => ['nullable', 'string'],
            'isActive' => ['nullable', 'boolean'],
            'onboardingComplete' => ['nullable', 'boolean'],
            // A13 — matches a lecturer whose user holds any role grant
            // scoped to this major program (user_roles.major_program_id);
            // see UserModuleService::listLecturers().
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
