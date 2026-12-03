<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateLecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'userId' => ['nullable', 'integer', 'exists:users,id', 'required_without:email'],
            // Create-or-Attach, added 2026-09-23 — `exists:users,email`
            // deliberately dropped: an email with no matching User used to
            // 422 here with no actionable next step ("The selected email
            // is invalid."), forcing a separate POST /auth/users call
            // first. UserModuleService::createLecturer() now creates the
            // User inline when this doesn't resolve to an existing one.
            'email' => ['nullable', 'email', 'required_without:userId'],
            'firstName' => ['required', 'string', 'max:100'],
            'middleName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'phoneNumber' => ['nullable', 'string', 'max:20'],
            'staffNumber' => ['required', 'string', 'max:30', Rule::unique('lecturers', 'staff_number')],
            // Relaxed from required, 2026-09-24 — direct request: "some
            // [major programs] do not have faculties and some do not
            // have departments... the form should be dynamic." Neither
            // field is real business data on Lecturer beyond
            // department_id itself (there's no lecturers.faculty_id at
            // all — Faculty is purely a UI narrowing step); the tutor's
            // actual scope is majorProgramId, via the role grant below,
            // unaffected either way. A major program whose real
            // structure genuinely has no Department layer (e.g.
            // Certificate/Foundational Programmes' Moodle categories
            // attach Programs directly under the major program, no
            // Faculty/Department in between) now creates a Lecturer
            // with department_id left null instead of being forced to
            // pick a wrong/unrelated one just to satisfy validation.
            'departmentId' => ['nullable', 'integer', 'exists:departments,id'],
            'facultyId' => ['nullable', 'integer', 'exists:faculties,id'],
            // A49 — tutors teach across major programs; the tutor role grant is unscoped. Kept
            // accepted (deprecated) rather than removed, in case a caller still sends one.
            'majorProgramId' => ['nullable', 'integer', 'exists:major_programs,id'],
            'designation' => ['required', 'string', 'max:100'],
            'specialization' => ['nullable', 'string', 'max:200'],
            'officeLocation' => ['nullable', 'string', 'max:100'],
            'officePhone' => ['nullable', 'string', 'max:20'],
            'dateOfBirth' => ['nullable', 'date'],
            'gender' => ['nullable', Rule::in(['MALE', 'FEMALE'])],
            'nationality' => ['nullable', 'string', 'max:60'],
            'stateOfOrigin' => ['nullable', 'string', 'max:50'],
            'qualifications' => ['nullable', 'string'],
            'researchAreas' => ['nullable', 'string'],
            'publications' => ['nullable', 'string'],
            'bio' => ['nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->filled('facultyId') && $this->filled('departmentId') && ! DB::table('departments')
                ->where('id', $this->input('departmentId'))
                ->where('faculty_id', $this->input('facultyId'))
                ->exists()) {
                $validator->errors()->add('departmentId', 'The department must belong to the selected faculty.');
            }

            if (DB::table('staff')->where('staff_number', $this->input('staffNumber'))->exists()) {
                $validator->errors()->add('staffNumber', 'The staff number is already assigned to a staff profile.');
            }
        });
    }
}
