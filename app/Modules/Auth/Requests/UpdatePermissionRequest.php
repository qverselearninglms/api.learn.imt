<?php

namespace App\Modules\Auth\Requests;

use App\Models\Auth\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $permission = $this->route('permission');
        $permissionId = $permission instanceof Permission ? $permission->id : $permission;

        return [
            'resource' => [
                'required',
                'string',
                'max:100',
                Rule::unique('permissions', 'resource')
                    ->where(fn ($query) => $query->where('action', $this->input('action')))
                    ->ignore($permissionId),
            ],
            'action' => ['required', 'string', 'max:50'],
            'module' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
        ];
    }
}
