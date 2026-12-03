<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApplyReconcileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // No `exists:` rule deliberately — API_CONTRACTS.md §1 documents
            // an unknown previewId as 404 PREVIEW_NOT_FOUND, not a generic
            // 422; that check happens in MoodleReconcileService::apply().
            'previewId' => ['required', 'uuid'],
        ];
    }
}
