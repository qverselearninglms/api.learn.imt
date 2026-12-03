<?php

namespace App\Modules\Academic\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateFacultyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $facultyId = $this->route('faculty')?->id;

        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'code' => ['sometimes', 'string', 'max:10', Rule::unique('faculties', 'code')->ignore($facultyId)],
            'description' => ['sometimes', 'nullable', 'string'],
            'deanUserId' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'phoneNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            // A17 — see CreateFacultyRequest.
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            // TRIPLE_AUDIT_2026-09-13.md §2 "Reactivation" — destroy() only
            // ever sets isActive false (soft-deactivate); this is the only
            // way to flip it back to true. No cascade to Departments/
            // Programs in either direction — matches destroy()'s own
            // single-row scope.
            'isActive' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * academic_workflow.md §4: deanUserId is a User ID reference, not a Prisma
     * relation — must be validated manually to exist AND hold the dean role.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (! $this->has('deanUserId')) {
                return;
            }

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
