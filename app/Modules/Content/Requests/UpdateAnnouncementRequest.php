<?php

namespace App\Modules\Content\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:200'],
            'content' => ['sometimes', 'string'],
            'category' => ['sometimes', 'string', 'max:30'],
            'priority' => ['sometimes', 'in:low,normal,high,urgent'],
            'expiresAt' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
