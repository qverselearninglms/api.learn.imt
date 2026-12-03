<?php

namespace App\Modules\InstanceReset\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateResetRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'previewId' => ['required', 'string'],
            'confirmation' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }
}
