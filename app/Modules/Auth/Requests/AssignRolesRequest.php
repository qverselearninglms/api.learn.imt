<?php

namespace App\Modules\Auth\Requests;

use App\Models\Auth\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AssignRolesRequest extends FormRequest
{
    /**
     * The three roles a majorProgramId genuinely doesn't apply to —
     * matches sandbox/major-program-scoping/'s explicit
     * Student/Applicant/Super Admin exemption list exactly (tightened
     * 2026-09-17: originally mirrored only the frontend's
     * UNSCOPABLE_ROLE_NAME_PATTERN, which didn't cover `applicant`).
     * super_admin is unconditional access by design; student/applicant's
     * own program comes from THEIR OWN choice during admission (Major
     * Program Choice, A16), never something an admin assigns.
     */
    private const UNSCOPABLE_ROLE_PATTERN = '/student|applicant|super_?admin/i';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'roleIds' => ['required', 'array', 'min:1'],
            'roleIds.*' => ['integer', 'exists:roles,id'],
            // Major-Program Scoping, API_CONTRACTS.md §4. When provided,
            // every roleId is granted scoped to every majorProgramId
            // (cross-product) — the contract's own documented default,
            // simpler than positional pairing and sufficient unless a
            // single call needs different scopes per role.
            'majorProgramIds' => ['sometimes', 'array'],
            'majorProgramIds.*' => ['integer', 'exists:major_programs,id'],
        ];
    }

    /**
     * Bug fixed 2026-09-16, direct product instruction: "at creation of
     * these roles, they should be scoped by the particular program they
     * are involved with... asides the super admin." majorProgramIds was
     * purely optional here — omitting it (confirmed live: a real admin
     * account created with no majorProgramIds at all) silently granted
     * unrestricted access, since User::majorProgramScope() treats "zero
     * scoped UserRole rows" as 'ALL', not as "scoped to nothing" — the
     * exact same rule that correctly keeps a 0-1-major-program deployment
     * unaffected also meant an admin could be created with no scope by
     * simple omission, with no error at all. Now required whenever any
     * assigned role isn't student/super_admin.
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

            if ($needsScope && empty($this->input('majorProgramIds'))) {
                $validator->errors()->add(
                    'majorProgramIds',
                    'majorProgramIds is required when assigning any role other than student, applicant, or super_admin.'
                );
            }
        });
    }
}
