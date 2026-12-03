<?php

namespace App\Modules\Academic\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreateFacultyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:10', 'unique:faculties,code'],
            'description' => ['nullable', 'string'],
            'deanUserId' => ['nullable', 'integer', 'exists:users,id'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phoneNumber' => ['nullable', 'string', 'max:20'],
            // A17 — additive to the existing derived (Faculty -> Department
            // -> Program.majorProgramId) path, not a replacement for it.
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
        ];
    }

    /**
     * academic_workflow.md §4: deanUserId is a User ID reference, not a Prisma
     * relation — must be validated manually to exist AND hold the dean role.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $deanUserId = $this->input('deanUserId');
            if ($deanUserId === null) {
                return;
            }

            $dean = User::query()->with('roles')->find($deanUserId);
            if ($dean && ! $dean->hasAnyRole('dean')) {
                $validator->errors()->add('deanUserId', 'The selected user does not have the dean role.');
            }
        });
    }
}
