<?php

namespace App\Modules\LegacyMigration\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /system/legacy-migration/reconcile/apply (2026-11-26) */
class ReconcileApplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.userId' => ['required', 'integer', 'min:1'],
            // An admin's override of the proposal; omitted = the proposal.
            'items.*.levelNumber' => ['nullable', 'integer', 'min:100', 'max:900'],
            'items.*.entrySessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
        ];
    }
}
