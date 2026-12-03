<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contract C6 scope, enforced server-side on every read and write.
 * super_admin: all. admin/director: major program(s) of their scoped
 * user_roles (no scoped grant = all, exactly User::majorProgramScope()).
 * dean: courses owned by a department of a faculty they lead. hod: courses
 * owned by a department they head. tutor: offerings they lecture.
 * A user holding several roles gets the UNION of those scopes; a user with
 * none of them sees nothing. Out of scope = 404 (single) / filtered (lists).
 */
class ResultScope
{
    /** @var array<int, list<string>> */
    private array $roleCache = [];

    /** @return list<string> */
    public function roles(User $user): array
    {
        return $this->roleCache[$user->id] ??= $user->roles()->pluck('name')->map(fn ($n) => strtolower($n))->all();
    }

    public function isTutorOnly(User $user): bool
    {
        $roles = $this->roles($user);

        return in_array('tutor', $roles, true) && array_intersect($roles, ['super_admin', 'admin', 'dean', 'hod', 'director']) === [];
    }

    /** Highest-privilege role name, used for creator_role on adjustment batches. */
    public function primaryRole(User $user): string
    {
        foreach (['super_admin', 'admin', 'dean', 'hod', 'director', 'tutor', 'student'] as $role) {
            if (in_array($role, $this->roles($user), true)) {
                return strtoupper($role);
            }
        }

        return 'USER';
    }

    /** True when no scope narrowing can apply (skip the per-offering EXISTS on big analytics scans). */
    public function isUnrestricted(User $user): bool
    {
        $roles = $this->roles($user);
        if (in_array('super_admin', $roles, true)) {
            return true;
        }

        return array_intersect($roles, ['dean', 'hod', 'tutor']) === [] && array_intersect($roles, ['admin', 'director']) !== [] && $user->majorProgramScope() === 'ALL';
    }

    public function isAdminLevel(User $user): bool
    {
        return array_intersect($this->roles($user), ['super_admin', 'admin']) !== [];
    }

    /** @return Builder<CourseOffering> */
    public function offerings(User $user, ?int $narrowMajorProgramId = null): Builder
    {
        $roles = $this->roles($user);
        $query = CourseOffering::query();

        if (in_array('super_admin', $roles, true)) {
            return $this->narrow($query, $narrowMajorProgramId);
        }

        $query->where(function (Builder $scope) use ($user, $roles) {
            $any = false;

            if (array_intersect($roles, ['admin', 'director']) !== []) {
                $any = true;
                $mp = $user->majorProgramScope();
                if ($mp === 'ALL') {
                    $scope->orWhereRaw('1 = 1');
                } else {
                    $ids = collect($mp)->pluck('id')->all();
                    $scope->orWhereHas('academicSession', fn (Builder $q) => $q->whereIn('major_program_id', $ids ?: [0]));
                }
            }

            if (in_array('dean', $roles, true)) {
                $any = true;
                $scope->orWhereHas('course', fn (Builder $q) => $q->whereIn('owning_department_id', DB::table('departments')
                    ->join('faculties', 'faculties.id', '=', 'departments.faculty_id')
                    ->where('faculties.dean_user_id', $user->id)->select('departments.id')));
            }

            if (in_array('hod', $roles, true)) {
                $any = true;
                $scope->orWhereHas('course', fn (Builder $q) => $q->whereIn('owning_department_id', DB::table('departments')->where('hod_user_id', $user->id)->select('id')));
            }

            if (in_array('tutor', $roles, true)) {
                $any = true;
                $lecturerId = $user->lecturer()->value('id');
                $scope->orWhereHas('lecturers', fn (Builder $q) => $q->where('lecturer_id', $lecturerId ?? 0));
            }

            if (! $any) {
                $scope->whereRaw('1 = 0');
            }
        });

        return $this->narrow($query, $narrowMajorProgramId);
    }

    /**
     * B20.2 — an offering's real owner is the program(s) its course belongs to
     * (course.programCourses.program.majorProgramId), not the academic session it
     * happens to sit in. Every major program's courses currently sit inside one
     * shared session (B20.3, a data problem, not a code one), so filtering by the
     * session's own majorProgramId returned every offering for every narrow.
     *
     * @param Builder<CourseOffering> $query
     */
    private function narrow(Builder $query, ?int $majorProgramId): Builder
    {
        return $majorProgramId === null
            ? $query
            : $query->whereHas('course.programCourses.program', fn (Builder $q) => $q->where('major_program_id', $majorProgramId));
    }

    /** The offering a grade row belongs to ((course, semester) is unique), 404 when out of scope. */
    public function offeringForGrade(User $user, \App\Models\Result\Grade $grade): CourseOffering
    {
        $offering = $this->offerings($user)->where('course_id', $grade->course_id)->where('semester_id', $grade->semester_id)->first();
        abort_if($offering === null, Response::HTTP_NOT_FOUND, 'Grade not found.');

        return $offering;
    }

    /** Single-record access: 404 (never 403) when the offering is out of scope. */
    public function offeringOrFail(User $user, int $offeringId): CourseOffering
    {
        $offering = $this->offerings($user)->whereKey($offeringId)->first();
        abort_if($offering === null, Response::HTTP_NOT_FOUND, 'Offering not found.');

        return $offering;
    }
}
