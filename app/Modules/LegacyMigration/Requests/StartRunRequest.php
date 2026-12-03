<?php

namespace App\Modules\LegacyMigration\Requests;

use App\Modules\LegacyMigration\Steps\StepCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;   // super_admin is enforced in the controller
    }

    public function rules(): array
    {
        return [
            'step' => ['required', 'string', Rule::in(StepCatalogue::keys())],
            'dryRun' => ['required', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'confirmation' => ['nullable', 'string', 'max:40'],
        ];
    }
}
