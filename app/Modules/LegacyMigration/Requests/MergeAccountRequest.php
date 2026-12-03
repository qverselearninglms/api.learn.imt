<?php

namespace App\Modules\LegacyMigration\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /system/legacy-migration/accounts/merge (2026-11-29). */
class MergeAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fromUserId' => ['required', 'integer', 'exists:users,id'],
            'intoUserId' => ['required', 'integer', 'exists:users,id', 'different:fromUserId'],
        ];
    }
}
