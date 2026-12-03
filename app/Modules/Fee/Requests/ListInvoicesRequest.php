<?php

namespace App\Modules\Fee\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListInvoicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['nullable', 'integer', 'exists:users,id'],
            'studentId' => ['nullable', 'integer', 'exists:students,id'],
            'sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'status' => ['nullable', 'in:PENDING,PARTIALLY_PAID,PAID,OVERDUE,CANCELLED,WAIVED'],
            'feeTypeId' => ['nullable', 'integer', 'exists:fee_types,id'],
            'facultyName' => ['nullable', 'string'],
            'departmentName' => ['nullable', 'string'],
            'level' => ['nullable', 'integer'],
            // Major-Program Scoping enforcement (added 2026-09-14) — see
            // ScopesByMajorProgram::applyMajorProgramScope().
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
