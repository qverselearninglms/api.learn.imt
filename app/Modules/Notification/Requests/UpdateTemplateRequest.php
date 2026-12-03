<?php

namespace App\Modules\Notification\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('template')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:50', Rule::unique('notification_templates', 'name')->ignore($id)],
            'subject' => ['sometimes', 'string', 'max:200'],
            'body' => ['sometimes', 'string'],
            'channel' => ['sometimes', 'in:EMAIL,SMS,IN_APP,PUSH'],
        ];
    }
}
