<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PUT /moodle-sync/login-page (2026-11-26) */
class UpdateMoodleLoginPageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // null or "" removes the Alternate login URL.
            'alternateLoginUrl' => ['present', 'nullable', 'string', 'max:255', 'url', 'regex:#^https?://#i'],
        ];
    }
}
