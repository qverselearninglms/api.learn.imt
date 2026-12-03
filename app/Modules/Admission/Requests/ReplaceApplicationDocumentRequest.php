<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admissions/applications/:applicationId/documents/:docId —
 * admission_README.md addendum §5. Replaces the stored file, keeps the
 * same id/type.
 */
class ReplaceApplicationDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,heic,heif,pdf,doc,docx', 'max:5120'],
        ];
    }
}
