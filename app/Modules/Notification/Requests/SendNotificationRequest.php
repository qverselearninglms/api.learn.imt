<?php

namespace App\Modules\Notification\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['required', 'integer', 'exists:users,id'],
            'templateId' => ['nullable', 'integer', 'exists:notification_templates,id'],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'channel' => ['required', 'in:EMAIL,SMS,IN_APP,PUSH'],
        ];
    }
}
