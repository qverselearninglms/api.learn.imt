<?php

namespace App\Modules\Content\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string'],
            'category' => ['required', 'string', 'max:30'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'expiresAt' => ['nullable', 'date'],
            'isPublished' => ['sometimes', 'boolean'],
        ];
    }
}
