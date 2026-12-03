<?php

namespace App\Modules\Admission\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admissions/applications/:applicationId/documents — admission_README.md
 * addendum §5. Same file-size/MIME constraints as initial submission.
 */
class AddApplicationDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,heic,heif,pdf,doc,docx', 'max:5120'],
            'type' => ['required', 'string', 'max:30'],
        ];
    }
}
