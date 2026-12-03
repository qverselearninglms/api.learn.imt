<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Auth\Requests\AdminCreateUserRequest;
use App\Modules\Auth\Requests\RegisterRequest;
use App\Modules\Auth\Services\AuthTokenService;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RegistrationController extends Controller
{
    public function __construct(
        private readonly AuthTokenService $tokens,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * POST /auth/register — auth_README.md marks this Public with no role
     * assigned in the documented workflow. Deliberate deviation (2026-08-19,
     * explicit user instruction, superseding the 2026-07-30 one below):
     * every self-registered account now gets the `applicant` role, not
     * `student` — a fresh registration is an applicant until a real Student
     * record exists (StudentCreationService::createFromAdmission(), fired on
     * verified tuition payment or an admin-run bulk import), at which point
     * `applicant` is swapped for `student` (see assignStudentRole() there).
     * `applicant`-scoped endpoints (admission application submission) don't
     * actually role-gate on it — "Authenticated" is enough — so this only
     * changes what hasAnyRole('student') reports before that promotion.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $payload = $request->validated();

        /** @var User $user */
        $user = User::query()->create([
            'email' => $payload['email'],
            'username' => $payload['username'],
            'password_hash' => Hash::make($payload['password']),
            'first_name' => $payload['firstName'] ?? null,
            'middle_name' => $payload['middleName'] ?? null,
            'last_name' => $payload['lastName'] ?? null,
            'phone_number' => $payload['phoneNumber'] ?? null,
            'is_active' => true,
            'is_verified' => false,
        ]);

        $applicantRole = Role::query()->where('name', 'applicant')->first();

        if ($applicantRole instanceof Role) {
            $user->roles()->attach($applicantRole->id);
        }

        $tokenPair = $this->tokens->issueTokenPair($user);

        $this->audit->log([
            'userId' => $user->id,
            'action' => 'CREATE',
            'entityType' => 'User',
            'entityId' => $user->id,
            'newValues' => $user->only(['email', 'username', 'first_name', 'middle_name', 'last_name', 'phone_number', 'is_active', 'is_verified']),
        ]);
        Log::info('User registered', ['userId' => $user->id, 'email' => $user->email]);

        return response()->json([
            'accessToken' => $tokenPair['token'],
            'refreshToken' => $tokenPair['refreshToken'],
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'username' => $user->username,
                'roles' => $user->roles()->pluck('name')->values()->all(),
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * POST /auth/users — NOT in auth_README.md or user_README.md (the only
     * documented admin-driven creation paths are `POST /users/lecturers` and
     * `POST /users/staff`, both of which promote an EXISTING user rather than
     * creating a new account). Added 2026-07-30 on explicit user instruction:
     * lets an admin create an account and assign one or more roles in a
     * single call, instead of two separate requests (register, then
     * `POST /auth/users/:userId/roles`). Deliberate, documented deviation
     * from the strict-conformance mandate elsewhere in this project — see
     * PROJECT_TRACKER.md.
     */
    public function createByAdmin(AdminCreateUserRequest $request): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        abort_unless($admin instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $admin->loadMissing('roles');
        abort_unless($admin->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        $payload = $request->validated();

        abort_unless(
            $admin->isSuperAdmin()
                || ! Role::query()->whereIn('id', $payload['roleIds'])->where('name', 'super_admin')->exists(),
            Response::HTTP_FORBIDDEN,
            'Only a super admin can create an account with the super_admin role.'
        );

        /** @var User $user */
        $user = User::query()->create([
            'email' => $payload['email'],
            'username' => $payload['username'],
            // Invitation model (2026-11-12): the account starts with a random
            // password nobody knows. The person sets their own through the
            // emailed link (sendOnboardingEmail below), then signs in.
            'password_hash' => Hash::make(Str::password(32)),
            'first_name' => $payload['firstName'] ?? null,
            'middle_name' => $payload['middleName'] ?? null,
            'last_name' => $payload['lastName'] ?? null,
            'phone_number' => $payload['phoneNumber'] ?? null,
            'is_active' => true,
            'is_verified' => true,
            'must_reset_password' => true,
        ]);

        // Major-Program Scoping, API_CONTRACTS.md §5 — same cross-product
        // resolution as the standalone role-assignment endpoint (§4).
        // Omitting majorProgramIds grants unscoped roles, today's behavior.
        $majorProgramIds = $payload['majorProgramIds'] ?? [];
        if ($majorProgramIds === []) {
            $user->roles()->attach($payload['roleIds']);
        } else {
            foreach ($payload['roleIds'] as $roleId) {
                foreach ($majorProgramIds as $majorProgramId) {
                    UserRole::query()->updateOrCreate([
                        'user_id' => $user->id,
                        'role_id' => $roleId,
                        'major_program_id' => $majorProgramId,
                    ]);
                }
            }
        }
        $user->load('roles');

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'CREATE',
            'entityType' => 'User',
            'entityId' => $user->id,
            'newValues' => [
                ...$user->only(['email', 'username', 'first_name', 'middle_name', 'last_name', 'phone_number', 'is_active', 'is_verified']),
                'roleIds' => $payload['roleIds'],
            ],
        ]);
        Log::info('User created by admin', ['adminId' => $admin->id, 'userId' => $user->id, 'roleIds' => $payload['roleIds']]);

        [$emailSent, $emailError] = app(UserModuleService::class)->sendOnboardingEmail($user, null, null, $admin);

        return response()->json([
            'data' => [
                'id' => $user->id,
                'email' => $user->email,
                'username' => $user->username,
                'firstName' => $user->first_name,
                'middleName' => $user->middle_name,
                'lastName' => $user->last_name,
                'phoneNumber' => $user->phone_number,
                'isActive' => $user->is_active,
                'isVerified' => $user->is_verified,
                'mustResetPassword' => true,
                'invitationSent' => $emailSent,
                'invitationError' => $emailError,
                'roles' => $user->roles->map(fn(Role $role): array => ['id' => $role->id, 'name' => $role->name])->values()->all(),
            ],
        ], Response::HTTP_CREATED);
    }
}
