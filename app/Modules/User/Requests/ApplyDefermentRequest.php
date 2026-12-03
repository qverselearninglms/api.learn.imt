<?php

namespace App\Modules\User\Requests;

use App\Modules\User\Services\DefermentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /users/students/me/deferment (2026-12-03) */
class ApplyDefermentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'targetYear' => ['required', 'string', 'regex:/^\d{4}\/\d{4}$/'],
            'reasonCategory' => ['required', Rule::in(DefermentService::CATEGORIES)],
            'reason' => ['required', 'string', 'min:20', 'max:3000'],
            // Supporting documents (2026-12-03): PDF or images, 5 MB each.
            'documents' => ['nullable', 'array', 'max:'.DefermentService::MAX_DOCUMENTS],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    public function messages(): array
    {
        return [
            'documents.*.mimes' => 'Documents must be PDF or image files (JPG, PNG, WEBP).',
            'documents.*.max' => 'Each document must be 5 MB or smaller.',
        ];
    }
}
