<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PUT /moodle-sync/login-page/logout-redirect (2026-11-27). */
class UpdateMoodleLogoutRedirectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // null or "" removes auth_userkey's Logout redirect URL.
            'logoutRedirectUrl' => ['present', 'nullable', 'string', 'max:255', 'url', 'regex:#^https?://#i'],
        ];
    }
}
