<?php

namespace App\Models;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User\Lecturer;
use App\Models\User\Staff;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The core account record for every person in the system — students, staff,
 * tutors, and administrators alike all share this one table. Role-based
 * access is layered on top via the `roles` relation and `hasAnyRole()`,
 * which every controller's authorization check ultimately calls through.
 */
class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $guarded = [];

    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_verified' => 'boolean',
        'must_reset_password' => 'boolean',
        'last_login_at' => 'datetime',
        'imported_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /** Laravel auth looks here instead of the conventional `password` column. */
    public function getAuthPassword(): string
    {
        return $this->password_hash ?? '';
    }

    /** The student profile (matric number, program, level, etc.), if this user is a student. */
    public function student(): HasOne
    {
        return $this->hasOne(Student::class);
    }

    /** The tutor/lecturer profile (department, designation, etc.), if this user teaches. */
    public function lecturer(): HasOne
    {
        return $this->hasOne(Lecturer::class);
    }

    /** The staff profile, if this user holds an operational staff position. */
    public function staff(): HasOne
    {
        return $this->hasOne(Staff::class);
    }

    /** Raw user-role pivot rows, for callers that need the join records directly. */
    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /** The roles assigned to this user, used throughout the app for authorization. */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    /** Query scope: free-text match across email, username, and name fields. */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        $search = trim($search);

        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $builder) use ($search) {
            $builder
                ->where('email', 'like', "%{$search}%")
                ->orWhere('username', 'like', "%{$search}%")
                ->orWhere('first_name', 'like', "%{$search}%")
                ->orWhere('middle_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%");
        });
    }

    /**
     * The single choke point every authorization check in the app calls
     * through (controllers, the `EnsureUserHasRole` middleware, etc.).
     * `super_admin` is a hard-coded unconditional bypass — anyone holding
     * it passes every check regardless of what roles were asked for. Every
     * other role must appear in the requested list to pass. Matching is
     * case-insensitive on both sides.
     */
    public function hasAnyRole(array|string $roles): bool
    {
        $assignedRoles = $this->relationLoaded('roles')
            ? $this->roles
            : $this->roles()->get(['name']);

        $assignedRoleNames = $assignedRoles
            ->pluck('name')
            ->map(static fn(string $role): string => Str::lower($role));

        if ($assignedRoleNames->contains('super_admin')) {
            return true;
        }

        $expected = collect(Arr::wrap($roles))
            ->map(static fn(string $role): string => Str::lower($role));

        return $assignedRoleNames
            ->intersect($expected)
            ->isNotEmpty();
    }

    /**
     * Super-admin is a platform-owner role, not an operational permission.
     * Keeping this predicate on the user model makes the boundary reusable by
     * controllers and prevents authorization rules from drifting.
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasAnyRole('super_admin');
    }

    /**
     * Checks the caller's assigned permissions (via their roles), not just
     * their role name — `$permissionName` is the Permission catalog's
     * `resource.action` name (e.g. "financial-summary.view"). Added
     * 2026-09-12: until now nothing in this codebase actually consulted the
     * Permission/Role/RolePermission tables for an authorization decision —
     * every existing check used hasAnyRole() with a hard-coded role list,
     * which is why BURSARY/DEAN/DIRECTOR still 403'd on report endpoints
     * even after being granted the exact permission their own catalog entry
     * claims to require (see the BURSARY/DIRECTOR 403 bug report). super_admin
     * still bypasses unconditionally, matching hasAnyRole()'s own contract.
     */
    public function hasPermission(string $permissionName): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', fn($query) => $query->where('name', $permissionName))
            ->exists();
    }

    public function hasAnyPermission(array $permissionNames): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->roles()
            ->whereHas('permissions', fn($query) => $query->whereIn('name', $permissionNames))
            ->exists();
    }

    /**
     * Major-Program Scoping, API_CONTRACTS.md §1 — the set of MajorProgram
     * rows this user's role grants are scoped to, resolved from their
     * user_roles rows' major_program_id. super_admin gets the "ALL"
     * sentinel (per the contract: new major programs created later must be
     * visible immediately without re-granting anything).
     *
     * BACKEND_WORK_STILL_NEEDED (2026-09-14) A4 — enforcement was deferred
     * when this was added; wiring it up surfaced a real ambiguity this
     * method has to resolve, not just expose: UserRole.major_program_id is
     * null on every role grant that predates this feature (every existing
     * admin/director/dean/bursary account today), and the model's own docs
     * call null "SUPER_ADMIN's permanent state" — i.e. scoping is meant to
     * be opt-in per grant, not a default restriction. So "ALL" isn't only
     * for super_admin: a user with ZERO scoped grants (every UserRole row
     * null) is unrestricted too — exactly today's pre-feature behavior,
     * preserved for every account until an admin actually scopes one of
     * their role grants. Only once at least one scoped grant exists does
     * this return a real (possibly empty, if every scoped MajorProgram was
     * since deleted) list — and every scope-enforcing query treats that
     * list literally, including empty, never falling back to unfiltered.
     *
     * @return list<array{id: int, code: string, name: string}>|'ALL'
     */
    public function majorProgramScope(): array|string
    {
        if ($this->isSuperAdmin()) {
            return 'ALL';
        }

        $hasAnyScopedGrant = UserRole::query()->where('user_id', $this->id)->whereNotNull('major_program_id')->exists();
        if (! $hasAnyScopedGrant) {
            return 'ALL';
        }

        return UserRole::query()
            ->where('user_id', $this->id)
            ->whereNotNull('major_program_id')
            ->with('majorProgram')
            ->get()
            ->pluck('majorProgram')
            ->filter()
            ->unique('id')
            ->values()
            ->map(fn($majorProgram) => [
                'id' => $majorProgram->id,
                'code' => $majorProgram->code,
                'name' => $majorProgram->name,
            ])
            ->all();
    }

    /**
     * A49 — departments this user heads and faculties they lead, independent of any
     * major-program grant (hod/dean are unscoped; this is their real reach).
     *
     * @return array{departmentIds: list<int>, facultyIds: list<int>}
     */
    public function leads(): array
    {
        return [
            'departmentIds' => \App\Models\Academic\Department::query()->where('hod_user_id', $this->id)->pluck('id')->values()->all(),
            'facultyIds' => \App\Models\Academic\Faculty::query()->where('dean_user_id', $this->id)->pluck('id')->values()->all(),
        ];
    }
}
