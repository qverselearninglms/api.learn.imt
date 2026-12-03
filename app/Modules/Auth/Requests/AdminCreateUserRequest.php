<?php

namespace App\Modules\Auth\Requests;

use App\Models\Auth\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdminCreateUserRequest extends FormRequest
{
    /** Same as AssignRolesRequest::UNSCOPABLE_ROLE_PATTERN — see its docblock. */
    private const UNSCOPABLE_ROLE_PATTERN = '/student|applicant|super_?admin/i';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'username' => ['required', 'string', 'max:100', 'unique:users,username'],
            // Ignored since 2026-11-12: invited people set their own
            // password through the emailed link. Still accepted so an older
            // frontend that sends one keeps working.
            'password' => ['sometimes', 'nullable', 'string', 'max:255'],
            'firstName' => ['nullable', 'string', 'max:100'],
            'middleName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['nullable', 'string', 'max:100'],
            'phoneNumber' => ['nullable', 'string', 'max:20'],
            'roleIds' => ['required', 'array', 'min:1'],
            'roleIds.*' => ['integer', 'exists:roles,id'],
            // Major-Program Scoping, API_CONTRACTS.md §5 — same cross-product
            // resolution as role assignment (§4); omit for STUDENT/SUPER_ADMIN
            // creation, today's unscoped behavior unchanged. Required for
            // every other role — see withValidator() below.
            'majorProgramIds' => ['sometimes', 'array'],
            'majorProgramIds.*' => ['integer', 'exists:major_programs,id'],
        ];
    }

    /**
     * Bug fixed 2026-09-16 — see AssignRolesRequest::withValidator()'s
     * docblock for the full story; this endpoint is the other place a
     * user's roles get set (create + assign in one call) and had the
     * identical gap, confirmed live the same way (a real admin account
     * created via this exact route with majorProgramIds omitted).
     *
     * Tightened 2026-09-17 to match sandbox/major-program-scoping/'s own
     * "C/D — Revised 2026-09-16" section exactly: creation specifically
     * (as opposed to AssignRolesRequest's later, rarer "grant an
     * additional scope" case) wants exactly one scope per scoped role,
     * not the general "at least one" this first shipped with — "one
     * scope, one role, one person" is the stated creation-time shape.
     * Student/Applicant (their scope is derived, never assigned) and
     * Super Admin (always unscoped) stay exempt, now including
     * `applicant` specifically — the original pattern only matched
     * `student`, which would have wrongly required a scope for
     * applicant-role creation too.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $roleIds = $this->input('roleIds', []);
            if (! is_array($roleIds) || $roleIds === []) {
                return;
            }

            $needsScope = Role::query()->whereIn('id', $roleIds)->pluck('name')
                ->contains(fn($name) => ! preg_match(self::UNSCOPABLE_ROLE_PATTERN, $name));

            if (! $needsScope) {
                return;
            }

            $majorProgramIds = $this->input('majorProgramIds');

            if (empty($majorProgramIds)) {
                $validator->errors()->add(
                    'majorProgramIds',
                    'majorProgramIds is required when assigning any role other than student, applicant, or super_admin.'
                );

                return;
            }

            if (is_array($majorProgramIds) && count($majorProgramIds) > 1) {
                $validator->errors()->add(
                    'majorProgramIds',
                    'Exactly one majorProgramId is required at account creation — grant additional scopes afterward via role assignment instead.'
                );
            }
        });
    }
}
