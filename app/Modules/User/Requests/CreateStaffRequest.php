<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CreateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Create-or-Attach, added 2026-09-23 — `email` is now a valid
            // alternative to `userId`, matching CreateLecturerRequest's
            // own pattern; whichever is given, UserModuleService::
            // createStaff() attaches to an existing User if one resolves,
            // or creates one inline (see that method's docblock) if not.
            'userId' => ['nullable', 'integer', 'exists:users,id', 'required_without:email'],
            'email' => ['nullable', 'email', 'required_without:userId'],
            // STILL_MISSING_AFTER_HANDOFF_2026-09.md §7 — lets this endpoint
            // create a specialized staff account (bursary/dean/hod/director)
            // instead of always defaulting to the plain 'staff' role.
            'roleId' => ['nullable', 'integer', 'exists:roles,id'],
            // Major-Program Scoping, added 2026-09-22 (per-endpoint
            // inventory A36 — previously not accepted at all). Deliberately
            // nullable, unlike Lecturer's own required majorProgramId
            // (CreateLecturerRequest): roleId above can name a genuinely
            // institution-wide role (bursary/dean/hod/director), which has
            // no single major program to scope to — see
            // UserModuleService::assignRole()'s own optional param.
            // A27/A36: staff, bursary, director stay scoped to exactly one major program at
            // creation. A49 (2026-09-27): hod and dean are no longer major-program scoped at
            // all — their reach is the department they head / faculty they lead, across every
            // major program those sit in — so majorProgramId is not required for them.
            'majorProgramId' => [Rule::requiredIf(fn () => ! $this->isHeadRole()), 'nullable', 'integer', 'exists:major_programs,id'],
            'firstName' => ['required', 'string', 'max:100'],
            'middleName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'phoneNumber' => ['nullable', 'string', 'max:20'],
            'staffNumber' => ['required', 'string', 'max:30', Rule::unique('staff', 'staff_number')],
            // A49 — hod's departmentId is the department they HEAD (sets departments.hod_user_id);
            // dean's facultyId is the faculty they LEAD (sets faculties.dean_user_id).
            'departmentId' => [Rule::requiredIf(fn () => $this->roleName() === 'hod'), 'nullable', 'integer', 'exists:departments,id'],
            'facultyId' => [Rule::requiredIf(fn () => $this->roleName() === 'dean'), 'nullable', 'integer', 'exists:faculties,id'],
            'designation' => ['required', 'string', 'max:100'],
            'jobTitle' => ['required', 'string', 'max:100'],
            'officeLocation' => ['nullable', 'string', 'max:100'],
            'officePhone' => ['nullable', 'string', 'max:20'],
            'dateOfBirth' => ['nullable', 'date'],
            'gender' => ['nullable', Rule::in(['MALE', 'FEMALE'])],
            'nationality' => ['nullable', 'string', 'max:60'],
            'stateOfOrigin' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (DB::table('lecturers')->where('staff_number', $this->input('staffNumber'))->exists()) {
                $validator->errors()->add('staffNumber', 'The staff number is already assigned to a lecturer profile.');
            }

            // A49 — one head per department, one dean per faculty (a person may head/lead several).
            if ($this->roleName() === 'hod' && $this->filled('departmentId')) {
                $existing = DB::table('departments')->where('id', $this->input('departmentId'))->value('hod_user_id');
                if ($existing !== null) {
                    $validator->errors()->add('departmentId', 'ALREADY_HAS_HEAD: this department already has a head. Choose a different department, or update the existing head\'s record.');
                }
            }
            if ($this->roleName() === 'dean' && $this->filled('facultyId')) {
                $existing = DB::table('faculties')->where('id', $this->input('facultyId'))->value('dean_user_id');
                if ($existing !== null) {
                    $validator->errors()->add('facultyId', 'ALREADY_HAS_HEAD: this faculty already has a dean. Choose a different faculty, or update the existing dean\'s record.');
                }
            }
        });
    }

    private function roleName(): ?string
    {
        if (! $this->filled('roleId')) {
            return null;
        }

        return DB::table('roles')->where('id', $this->input('roleId'))->value('name');
    }

    private function isHeadRole(): bool
    {
        return in_array($this->roleName(), ['hod', 'dean'], true);
    }
}
