<?php

namespace App\Modules\MoodleSync\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PushBulkUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userIds' => ['required', 'array', 'min:1'],
            'userIds.*' => ['integer', 'exists:users,id'],
        ];
    }
}
