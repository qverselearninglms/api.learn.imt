<?php

namespace App\Modules\Notification\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50', 'unique:notification_templates,name'],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string'],
            'channel' => ['required', 'in:EMAIL,SMS,IN_APP,PUSH'],
        ];
    }
}
