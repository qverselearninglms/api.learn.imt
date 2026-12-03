<?php

namespace App\Modules\Audit\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListAuditLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['nullable', 'integer', 'exists:users,id'],
            'action' => ['nullable', 'string', 'max:50'],
            // A48 (2026-09-25) — now accepts a comma-separated list (e.g.
            // "ResultSheet,GradeAdjustmentBatch") so the audit viewer's
            // "Results" category filter can show every entity type in
            // that category at once; max widened accordingly.
            'entityType' => ['nullable', 'string', 'max:255'],
            'entityId' => ['nullable', 'integer'],
            'startDate' => ['nullable', 'date'],
            'endDate' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
