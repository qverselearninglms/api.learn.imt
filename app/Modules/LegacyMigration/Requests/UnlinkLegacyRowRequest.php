<?php

namespace App\Modules\LegacyMigration\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /system/legacy-migration/links/unlink (2026-11-29). */
class UnlinkLegacyRowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['required', 'integer', 'exists:users,id'],
            'legacyTable' => ['required', Rule::in(['users', 'application_payments'])],
            'legacyId' => ['required', 'string', 'max:100'],
        ];
    }
}
