<?php

namespace App\Modules\InstanceReset\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LockInstanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }
}
