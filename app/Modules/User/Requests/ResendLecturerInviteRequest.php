<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResendLecturerInviteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'loginUrl' => ['nullable', 'string', 'url'],
            'templateId' => ['nullable', 'integer', 'exists:notification_templates,id'],
        ];
    }
}
