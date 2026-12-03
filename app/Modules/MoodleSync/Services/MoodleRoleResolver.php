<?php

namespace App\Modules\MoodleSync\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moodle role ids, looked up from Moodle itself (2026-11-25). They used to be
 * fixed in the code (student 5, editing teacher 3, teacher 4), which is only
 * right on a Moodle that kept the default ids. Each role is found by its
 * short name in Moodle's role table, cached for an hour, and re-checked to
 * still exist before use. When Moodle's database can't be read, the ids in
 * config/moodle.php (MOODLE_*_ROLE_ID) are used, as before.
 */
class MoodleRoleResolver
{
    /** Portal meaning => default Moodle short name (overridable in config). */
    public const ROLES = [
        'student' => 'student',
        'editingteacher' => 'editingteacher',
        'teacher' => 'teacher',
        'manager' => 'manager',
    ];

    private const FALLBACK = ['student' => 5, 'editingteacher' => 3, 'teacher' => 4, 'manager' => 1];

    /** @var array<string, int> resolved in this request */
    private array $memo = [];

    public function __construct(private readonly MoodleDbReader $moodleDb) {}

    public function student(): int
    {
        return $this->id('student');
    }

    /** The role a course's primary tutor gets (editing teacher). */
    public function editingTeacher(): int
    {
        return $this->id('editingteacher');
    }

    /** The role a course's other tutors get (non-editing teacher). */
    public function teacher(): int
    {
        return $this->id('teacher');
    }

    public function id(string $role): int
    {
        if (isset($this->memo[$role])) {
            return $this->memo[$role];
        }
        $shortname = $this->shortname($role);
        $key = "moodle.role_id.$shortname";

        try {
            $cached = Cache::get($key);
            if ($cached !== null && $this->moodleDb->table('role')->where('id', (int) $cached)->where('shortname', $shortname)->exists()) {
                return $this->memo[$role] = (int) $cached;
            }
            $id = $this->moodleDb->table('role')->where('shortname', $shortname)->value('id');
            if ($id !== null) {
                Cache::put($key, (int) $id, 3600);

                return $this->memo[$role] = (int) $id;
            }
            Log::warning('Moodle role not found by short name; using the configured id', ['role' => $role, 'shortname' => $shortname]);
        } catch (Throwable $e) {
            Log::warning('Moodle roles could not be read; using the configured id', ['role' => $role, 'error' => $e->getMessage()]);
        }

        return $this->memo[$role] = $this->configured($role);
    }

    /**
     * Where each id comes from, for the setup check.
     *
     * @return array<string, array{shortname: string, id: int|null, source: 'MOODLE'|'CONFIG', name: string|null}>
     */
    public function describe(): array
    {
        $out = [];
        foreach (array_keys(self::ROLES) as $role) {
            $shortname = $this->shortname($role);
            try {
                $row = $this->moodleDb->table('role')->where('shortname', $shortname)->first(['id', 'name', 'shortname']);
            } catch (Throwable) {
                $row = null;
            }
            $out[$role] = $row !== null
                ? ['shortname' => $shortname, 'id' => (int) $row->id, 'source' => 'MOODLE', 'name' => $row->name !== '' ? $row->name : $shortname]
                : ['shortname' => $shortname, 'id' => $this->configured($role), 'source' => 'CONFIG', 'name' => null];
        }

        return $out;
    }

    public function forget(): void
    {
        $this->memo = [];
        foreach (array_keys(self::ROLES) as $role) {
            Cache::forget('moodle.role_id.'.$this->shortname($role));
        }
    }

    private function shortname(string $role): string
    {
        return (string) config("moodle.role_shortnames.$role", self::ROLES[$role] ?? $role);
    }

    private function configured(string $role): int
    {
        return (int) match ($role) {
            'student' => config('moodle.roles.student', self::FALLBACK['student']),
            'editingteacher' => config('moodle.roles.teacher', self::FALLBACK['editingteacher']),
            default => self::FALLBACK[$role] ?? 0,
        };
    }
}
