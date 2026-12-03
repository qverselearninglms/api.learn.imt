<?php

namespace App\Modules\Academic\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Multi-Structure Portal restructure — nullable now (e.g. a
            // "School of Postgraduate Studies" modeled as a Department
            // with no Faculty parent — README.md §3's postgrad example).
            'facultyId' => ['nullable', 'integer', 'exists:faculties,id'],
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'parentAcademicUnitId' => ['nullable', 'integer', 'exists:academic_units,id'],
            'name' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:10', 'unique:departments,code'],
            'description' => ['nullable', 'string'],
            'hodUserId' => ['nullable', 'integer', 'exists:users,id'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phoneNumber' => ['nullable', 'string', 'max:20'],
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
