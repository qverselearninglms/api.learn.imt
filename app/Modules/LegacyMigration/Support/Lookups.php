<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;

/**
 * Cached lookups of things earlier steps created (sessions, levels,
 * programmes, ...). Reads go to the new DB, then the run's id map, so a dry
 * run can see what it would have created.
 */
class Lookups
{
    private array $cache = [];

    public function __construct(private readonly RunContext $ctx)
    {
    }

    public function majorProgramId(): ?int
    {
        // By code first; if the code was changed in Course Structure after the
        // import, the major program the migrated programmes already sit
        // under (2026-11-18: MAJOR_PROGRAM_MISSING after a rename).
        return $this->remember('major', fn () => $this->intOrNull(
            DB::table('major_programs')->where('code', config('legacy_migration.major_program_code'))->value('id')
            ?? DB::table('programs')->join('legacy_run_records', function ($j) {
                $j->on('legacy_run_records.new_id', '=', 'programs.id')->where('legacy_run_records.new_table', 'programs');
            })->whereNotNull('programs.major_program_id')->groupBy('programs.major_program_id')
                ->orderByRaw('COUNT(*) DESC')->value('programs.major_program_id')
        ));
    }

    public function roleId(string $name): ?int
    {
        return $this->remember("role:$name", fn () => $this->intOrNull(DB::table('roles')->where('name', $name)->value('id')));
    }

    /** academic_sessions.id for "2025/2026" (as normalised by LegacyValues::session()). */
    public function sessionId(?string $name): ?int
    {
        if ($name === null) {
            return null;
        }

        return $this->remember("session:$name", fn () => $this->intOrNull(DB::table('academic_sessions')->where('name', $name)->value('id'))
            ?? $this->ctx->mapGet('session', $name, 'academic_session'));
    }

    public function semesterId(?int $sessionId, ?int $number): ?int
    {
        if ($sessionId === null || $number === null) {
            return null;
        }

        return $this->remember("semester:$sessionId:$number", fn () => ($sessionId > 0
            ? $this->intOrNull(DB::table('semesters')->where('academic_session_id', $sessionId)->where('name', LegacyValues::semesterName($number))->value('id'))
            : null) ?? $this->ctx->mapGet('semester', "$sessionId:$number", 'semester'));
    }

    public function levelId(?int $numeric): ?int
    {
        if ($numeric === null) {
            return null;
        }

        return $this->remember("level:$numeric", fn () => $this->intOrNull(DB::table('levels')->where('numeric_value', $numeric)->value('id'))
            ?? $this->ctx->mapGet('level', (string) $numeric, 'level'));
    }

    public function departmentId(string|int|null $legacyDepartmentId): ?int
    {
        if ($legacyDepartmentId === null || $legacyDepartmentId === '' || (int) $legacyDepartmentId === 0) {
            return $this->defaultDepartmentId();
        }

        return $this->remember("dept:$legacyDepartmentId", fn () => $this->ctx->mapGet('departments', $legacyDepartmentId, 'department'))
            ?? $this->defaultDepartmentId();
    }

    public function defaultDepartmentId(): ?int
    {
        return $this->remember('dept:default', fn () => $this->ctx->mapGet('default', 'department', 'department'));
    }

    /** programs.id for (old department id, programme type key). */
    public function programId(string|int|null $legacyDepartmentId, string $type): ?int
    {
        $dept = ($legacyDepartmentId === null || $legacyDepartmentId === '' || (int) $legacyDepartmentId === 0) ? 'default' : (string) (int) $legacyDepartmentId;

        // A department id that no longer exists was folded into "default" by the structure step.
        return $this->remember("program:$dept:$type", fn () => $this->ctx->mapGet('program_key', "$dept:$type", 'program')
            ?? $this->findProgram($dept, $type)
            ?? $this->ctx->mapGet('program_key', "default:$type", 'program')
            ?? ($dept !== 'default' ? $this->findProgram('default', $type) : null));
    }

    /**
     * The department's programme of this type already in the database, when
     * the id map has no (or only a stale) entry for it, e.g. after an
     * Instance Reset or a programme recreated by hand. Re-maps it so later
     * lookups are direct. Found live 2026-11-12: Students failed with "No
     * programme for department #17 (DEGREE)" while programmes existed.
     */
    private function findProgram(string $dept, string $type): ?int
    {
        $degree = config("legacy_migration.program_types.$type.degree_type");
        $departmentId = $dept === 'default' ? $this->defaultDepartmentId() : $this->departmentId($dept);
        if ($degree === null || $departmentId === null || $departmentId <= 0) {
            return null;
        }
        $id = $this->intOrNull(DB::table('programs')->where('department_id', $departmentId)->where('degree_type', $degree)->orderBy('id')->value('id'));
        if ($id !== null) {
            $this->ctx->mapPut('program_key', "$dept:$type", 'program', 'programs', $id);
        }

        return $id;
    }

    public function courseId(string|int $legacyCourseId): ?int
    {
        return $this->remember("course:$legacyCourseId", fn () => $this->ctx->mapGet('courses', $legacyCourseId, 'course'));
    }

    /** New users.id for a legacy person (application_payments or users row). */
    public function userId(string $legacyTable, string|int $legacyId): ?int
    {
        return $this->ctx->mapGet($legacyTable, $legacyId, 'user');
    }

    public function studentId(string $legacyTable, string|int $legacyId): ?int
    {
        return $this->ctx->mapGet($legacyTable, $legacyId, 'student');
    }

    /**
     * The old portal stored a student's id in course registrations and
     * results WITHOUT saying which table it came from (application_payments
     * for online students, users for Excel-imported ones). Resolve it only
     * when exactly one side is a migrated student.
     *
     * @return array{0: ?int, 1: ?string}  [students.id, problem code]
     */
    public function studentOwner(string|int $legacyUserId): array
    {
        $key = "owner:$legacyUserId";
        if (! array_key_exists($key, $this->cache)) {
            $a = $this->studentId('application_payments', $legacyUserId);
            $u = $this->studentId('users', $legacyUserId);
            $this->cache[$key] = match (true) {
                $a !== null && $u !== null && $a !== $u => [null, 'AMBIGUOUS_OWNER'],
                $a !== null => [$a, null],
                $u !== null => [$u, null],
                default => [null, 'STUDENT_NOT_MIGRATED'],
            };
        }

        return $this->cache[$key];
    }

    /** Who invoices/admissions are "issued by": the super admin who started the run. */
    public function actorId(): int
    {
        return $this->remember('actor', function () {
            $id = $this->ctx->run->started_by;
            if ($id === null) {
                $id = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                    ->where('roles.name', 'super_admin')->orderBy('user_roles.user_id')->value('user_roles.user_id');
            }

            return (int) ($id ?? 0);
        });
    }

    /**
     * The session a date falls in (Sept–Aug academic year), e.g.
     * 2025-11-03 -> "2025/2026", 2026-03-01 -> "2025/2026".
     */
    public static function sessionForDate(?string $date): ?string
    {
        if ($date === null || ($ts = strtotime($date)) === false) {
            return null;
        }
        $year = (int) date('Y', $ts);
        $start = (int) date('n', $ts) >= 9 ? $year : $year - 1;

        return $start . '/' . ($start + 1);
    }

    public function forget(string $prefix): void
    {
        foreach (array_keys($this->cache) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->cache[$key]);
            }
        }
    }

    private function remember(string $key, callable $fn): mixed
    {
        if (! array_key_exists($key, $this->cache) || $this->cache[$key] === null) {
            $this->cache[$key] = $fn();
        }

        return $this->cache[$key];
    }

    private function intOrNull(mixed $v): ?int
    {
        return $v !== null ? (int) $v : null;
    }
}
