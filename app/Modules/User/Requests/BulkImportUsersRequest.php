<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkImportUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // CSV/TXT only for now - see UserModuleService::parseImportRows()'s
            // doc comment for why XLSX/XLS/XLSM support is on hold.
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
            // tutor_onboarding_workflow.md §1-2 — default false (today's
            // prior behavior, unchanged): generatedPassword stays in the
            // response for the caller to read directly.
            'sendWelcomeEmail' => ['nullable', 'boolean'],
            'loginUrl' => ['nullable', 'string', 'url'],
            'templateId' => ['nullable', 'integer', 'exists:notification_templates,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.mimes' => 'Only CSV/TXT files are supported for bulk import right now. XLSX/XLS/XLSM support is on hold pending a server-side PHP upgrade.',
        ];
    }
}
