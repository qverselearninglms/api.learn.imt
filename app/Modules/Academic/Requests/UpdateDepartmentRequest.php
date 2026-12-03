<?php

namespace App\Modules\Academic\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $departmentId = $this->route('department')?->id;

        return [
            'facultyId' => ['sometimes', 'nullable', 'integer', 'exists:faculties,id'],
            'majorProgramId' => ['sometimes', 'nullable', 'integer', 'exists:major_programs,id'],
            'parentAcademicUnitId' => ['sometimes', 'nullable', 'integer', 'exists:academic_units,id'],
            'name' => ['sometimes', 'string', 'max:200'],
            'code' => ['sometimes', 'string', 'max:10', Rule::unique('departments', 'code')->ignore($departmentId)],
            'description' => ['sometimes', 'nullable', 'string'],
            'hodUserId' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'phoneNumber' => ['sometimes', 'nullable', 'string', 'max:20'],
            // TRIPLE_AUDIT_2026-09-13.md §2 "Reactivation" — see
            // UpdateFacultyRequest's identical note.
            'isActive' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * academic_workflow.md §4: hodUserId is a User ID reference, not a Prisma
     * relation — must be validated manually to exist AND hold the hod role.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // A25: a Department hangs off a Faculty OR directly off an academic-structure node, never both.
            if ($this->filled('facultyId') && $this->filled('parentAcademicUnitId')) {
                $validator->errors()->add('parentAcademicUnitId', 'Provide either facultyId or parentAcademicUnitId, not both.');
            }

            if (! $this->has('hodUserId')) {
                return;
            }

            $hodUserId = $this->input('hodUserId');
            if ($hodUserId === null) {
                return;
            }

            $hod = User::query()->with('roles')->find($hodUserId);
            if ($hod && ! $hod->hasAnyRole('hod')) {
                $validator->errors()->add('hodUserId', 'The selected user does not have the hod role.');
            }
        });
    }
}
