<?php

namespace App\Modules\LegacyMigration\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResolveIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;   // super_admin is enforced in the controller
    }

    public function rules(): array
    {
        return ['note' => ['required', 'string', 'max:1000']];
    }
}
