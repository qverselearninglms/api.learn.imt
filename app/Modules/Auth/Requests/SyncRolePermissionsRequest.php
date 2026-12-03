<?php

namespace App\Modules\Auth\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncRolePermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'permissionIds' => ['required', 'array', 'min:1'],
            'permissionIds.*' => ['integer', 'exists:permissions,id'],
        ];
    }
}
