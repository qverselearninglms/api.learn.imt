<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\MoodleCurriculum;
use App\Modules\LegacyMigration\Support\Offerings;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Step 3 - courses, the programmes that take them (from the old course
 * categories), and an OPEN offering of each course in the current session.
 */
class CoursesStep extends Step
{
    public function key(): string
    {
        return 'courses';
    }

    public function title(): string
    {
        return 'Courses';
    }

    public function description(): string
    {
        return 'Creates every course (reusing any with the same code), links it to the programmes of its department using the old course categories, and opens it for the current session in its semester.';
    }

    public function legacyTables(): array
    {
        return ['courses'];
    }

    public function entities(): array
    {
        return ['course', 'program_course', 'offering'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        \App\Modules\LegacyMigration\Support\MoodleCurriculum::forgetLinked();   // a queue worker outlives one run
        $assignments = $ctx->legacy->table('course_assignments as a')
            ->join('course_categories as c', 'c.id', '=', 'a.course_category_id')
            ->orderBy('a.id')
            ->get(['a.id', 'a.course_id', 'a.credit_load', 'c.department_id', 'c.level', 'c.semester'])
            ->groupBy('course_id');

        // Fallback for courses the old portal never put in a course category:
        // their place in Moodle's category tree (see MoodleCurriculum).
        $moodle = new MoodleCurriculum();
        if ($moodle->unavailable !== null) {
            $ctx->warning('MOODLE_DB_UNAVAILABLE', 'course', null, null, 'Could not read Moodle categories, so courses missing from the old course categories cannot be placed from Moodle: ' . $moodle->unavailable);
        }

        $currentSession = $ctx->currentSession();
        $currentSessionId = $lookups->sessionId($currentSession);
        $defaultLevel = $lookups->levelId(100);
        $types = array_keys(config('legacy_migration.program_types'));

        $this->eachLegacy($ctx, 'courses', fn ($course) => $ctx->atomic('course', 'courses', $course->id, function () use ($ctx, $lookups, $course, $assignments, $moodle, $currentSessionId, $defaultLevel, $types) {
            $links = $assignments->get($course->id, collect());
            $first = $links->first();
            $code = Str::upper(preg_replace('/\s+/', ' ', trim((string) $course->course_code)));
            $fromMoodle = $first === null && $code !== '' ? $this->moodlePlacement($lookups, $moodle, $code) : null;
            $semester = $first !== null ? LegacyValues::semester($first->semester ?? null) : $fromMoodle['semester'] ?? null;

            $courseId = $ctx->mapGet('courses', $course->id, 'course');
            if ($courseId === null) {
                if ($code === '') {
                    $ctx->error('COURSE_CODE_MISSING', 'course', 'courses', $course->id, "Course \"{$course->course_title}\" has no code.");
                    $ctx->count('course', 'failed');

                    return;
                }
                $existing = DB::table('courses')->where('code', $code)->orWhere('code', str_replace(' ', '', $code))->value('id')
                    ?? MoodleCurriculum::portalCourseFor($code);
                if ($existing !== null) {
                    $courseId = (int) $existing;
                    $ctx->skip('course', 'A course with the same code already exists; reused it.');
                } else {
                    $stored = $code;
                    if (strlen($stored) > 15) {
                        $stored = substr(str_replace(' ', '', $stored), 0, 15);
                        $ctx->warning('COURSE_CODE_SHORTENED', 'course', 'courses', $course->id, "Course code \"$code\" is longer than 15 characters; stored as \"$stored\".");
                    }
                    $this->reportPlacement($ctx, $course->id, $code, $first, $fromMoodle);
                    $levelId = ($first !== null ? $lookups->levelId(LegacyValues::level($first->level ?? null)) : $fromMoodle['levelId'] ?? null) ?? $defaultLevel;
                    $courseId = $ctx->insert('courses', [
                        'code' => $stored,
                        'title' => mb_substr(trim((string) $course->course_title) ?: $stored, 0, 200),
                        'description' => LegacyValues::text($course->description, 65000),
                        'credit_units' => (int) ($first->credit_load ?? $fromMoodle['creditUnits'] ?? 0),
                        'course_type' => 'DEPARTMENTAL',
                        'level_id' => $levelId,
                        'curriculum_semester' => $semester,
                        'owning_department_id' => $first !== null ? $lookups->departmentId($first->department_id) : $fromMoodle['departmentId'] ?? null,
                        'is_active' => true,
                    ]);
                    $ctx->count('course', 'created');
                }
                $ctx->mapPut('courses', $course->id, 'course', 'courses', $courseId);
            } elseif ($fromMoodle !== null && $this->repairFromMoodle($ctx, $lookups, $courseId, $fromMoodle, $currentSessionId)) {
                $ctx->info('COURSE_PLACED_FROM_MOODLE', 'course', 'courses', $course->id, "Course $code had no old course category; placed from Moodle ({$fromMoodle['path']}).");
                $ctx->count('course', 'updated');
            } else {
                $ctx->skip('course', 'Already migrated in an earlier run.');
            }

            // Programmes that take this course: each department that has it in
            // an old course category, else the department it sits under in Moodle.
            $programIds = [];
            foreach ($links->pluck('department_id')->unique() as $legacyDept) {
                foreach ($types as $type) {
                    $programId = $ctx->mapGet('program_key', ((int) $legacyDept === 0 ? 'default' : (string) (int) $legacyDept) . ":$type", 'program');
                    if ($programId !== null) {
                        $programIds[] = $programId;
                    }
                }
            }
            if ($first === null && ($fromMoodle['programId'] ?? null) !== null) {
                $programIds = [$fromMoodle['programId']];
            } elseif ($first === null && ($fromMoodle['departmentId'] ?? null) !== null) {
                $programIds = DB::table('programs')->where('department_id', $fromMoodle['departmentId'])->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
            foreach (array_unique($programIds) as $programId) {
                $key = "$programId:$courseId";
                if ($ctx->mapGet('program_course', $key, 'program_course') !== null
                    || ($programId > 0 && $courseId > 0 && DB::table('program_courses')->where('program_id', $programId)->where('course_id', $courseId)->exists())) {
                    continue;
                }
                $id = $ctx->insert('program_courses', ['program_id' => $programId, 'course_id' => $courseId, 'is_required' => true]);
                $ctx->mapPut('program_course', $key, 'program_course', 'program_courses', $id);
                $ctx->count('program_course', 'created');
            }

            if ($currentSessionId !== null) {
                $semesterId = $lookups->semesterId($currentSessionId, $semester ?? 1);
                if ($semesterId !== null) {
                    Offerings::ensure($ctx, $courseId, $currentSessionId, $semesterId, 'OPEN');
                }
            }
        }), null, 'Courses');
    }

    /**
     * The course's place in Moodle, resolved to this app's level and
     * department ids. Null when Moodle has no course with this code.
     *
     * @return array{level: ?int, semester: ?int, department: ?string, path: string, creditUnits: ?int, levelId: ?int, departmentId: ?int}|null
     */
    private function moodlePlacement(Lookups $lookups, MoodleCurriculum $moodle, string $code): ?array
    {
        $p = $moodle->placement($code);
        if ($p === null) {
            return null;
        }
        // The portal's own link from LMS categories to programmes and
        // departments (Categories screen) first: ESUT's tree has a programme
        // between department and level ("Economics / B.Sc. Economics /
        // Level 100"), so the name above the level is a programme, not a
        // department (found live 2026-11-13: "department B.Sc. Economics not
        // found", courses imported with no programme).
        $programId = null;
        $departmentId = null;
        $units = DB::table('moodle_sync_categories as c')->join('academic_units as u', 'u.id', '=', 'c.academic_unit_id')
            ->whereIn('c.moodle_category_id', $p['categoryIds'] ?: [0])
            ->get(['c.moodle_category_id', 'u.program_id', 'u.department_id'])->keyBy('moodle_category_id');
        foreach ($p['categoryIds'] as $catId) {
            $u = $units->get($catId);
            if ($u === null) {
                continue;
            }
            $programId ??= $u->program_id !== null ? (int) $u->program_id : null;
            $departmentId ??= $u->department_id !== null ? (int) $u->department_id : null;
        }
        if ($programId !== null && $departmentId === null) {
            $departmentId = ($d = DB::table('programs')->where('id', $programId)->value('department_id')) !== null ? (int) $d : null;
        }
        if ($departmentId === null && $p['department'] !== null) {
            $name = Str::lower(trim($p['department']));
            $departmentId = ($d = DB::table('departments')->whereRaw('LOWER(TRIM(name)) = ?', [$name])->value('id')) !== null ? (int) $d : null;
            if ($departmentId === null && ($prog = DB::table('programs')->whereRaw('LOWER(TRIM(name)) = ?', [$name])->first(['id', 'department_id'])) !== null) {
                $programId = (int) $prog->id;
                $departmentId = $prog->department_id !== null ? (int) $prog->department_id : null;
            }
        }

        return $p + [
            'levelId' => $p['level'] !== null ? $lookups->levelId($p['level']) : null,
            'departmentId' => $departmentId,
            'programId' => $programId,
        ];
    }

    private function reportPlacement(RunContext $ctx, int|string $legacyId, string $code, ?object $first, ?array $fromMoodle): void
    {
        if ($first !== null) {
            return;
        }
        if ($fromMoodle === null) {
            $ctx->info('COURSE_NOT_IN_CURRICULUM', 'course', 'courses', $legacyId, "Course $code is not in any old course category and Moodle has no course with this code; it gets 100 level, 0 credit units and no programme.");

            return;
        }
        $missing = array_keys(array_filter([
            'level' => $fromMoodle['levelId'] === null,
            'semester' => $fromMoodle['semester'] === null,
            'department or programme "' . ($fromMoodle['department'] ?? '?') . '" (link its LMS category on the Categories screen)' => $fromMoodle['departmentId'] === null && ($fromMoodle['programId'] ?? null) === null,
        ]));
        $ctx->info('COURSE_PLACED_FROM_MOODLE', 'course', 'courses', $legacyId, "Course $code is not in any old course category; placed from Moodle ({$fromMoodle['path']})."
            . ($missing === [] ? '' : ' Not found in this app: ' . implode(', ', $missing) . '.')
            . ($fromMoodle['creditUnits'] === null ? ' Credit units are 0 (no "CU:" in the Moodle course summary).' : ''));
    }

    /**
     * A course an earlier run imported with no place (no old course category)
     * gets the Moodle placement, filling only what is still at its default,
     * and its current-session offering moves to the right semester when no
     * one is registered on it yet. True when anything changed.
     */
    private function repairFromMoodle(RunContext $ctx, Lookups $lookups, int $courseId, array $p, ?int $currentSessionId): bool
    {
        $course = DB::table('courses')->where('id', $courseId)->first(['level_id', 'curriculum_semester', 'owning_department_id', 'credit_units']);
        if ($course === null || DB::table('program_courses')->where('course_id', $courseId)->exists()) {
            return false;
        }
        $changes = array_filter([
            'level_id' => $p['levelId'] !== null && (int) $course->level_id !== $p['levelId'] ? $p['levelId'] : null,
            'curriculum_semester' => $course->curriculum_semester === null ? $p['semester'] : null,
            'owning_department_id' => $course->owning_department_id === null ? $p['departmentId'] : null,
            'credit_units' => (int) $course->credit_units === 0 ? $p['creditUnits'] : null,
        ], fn ($v) => $v !== null);
        if ($changes !== []) {
            $ctx->update('courses', $courseId, $changes);
        }

        // Its current-session offering was opened in semester 1 (the old
        // default); move it when Moodle says semester 2 and nobody has
        // registered on it yet.
        $sem1 = $currentSessionId !== null ? $lookups->semesterId($currentSessionId, 1) : null;
        $sem2 = $currentSessionId !== null ? $lookups->semesterId($currentSessionId, 2) : null;
        if ($p['semester'] === 2 && $sem1 !== null && $sem2 !== null) {
            $offeringId = DB::table('course_offerings')->where('course_id', $courseId)->where('semester_id', $sem1)->value('id');
            if ($offeringId !== null
                && ! DB::table('course_offerings')->where('course_id', $courseId)->where('semester_id', $sem2)->exists()
                && ! DB::table('student_enrollments')->where('offering_id', $offeringId)->exists()) {
                $ctx->update('course_offerings', (int) $offeringId, ['semester_id' => $sem2]);
                $ctx->mapPut('offering', "$courseId:$sem2", 'offering', 'course_offerings', (int) $offeringId);
                if (! $ctx->isDryRun()) {
                    DB::table('legacy_id_map')->where('legacy_table', 'offering')->where('legacy_id', "$courseId:$sem1")->where('entity', 'offering')->delete();
                }
                $changes['offering'] = true;
            }
        }

        // Programmes are linked by the caller; count that as a change too.
        return $changes !== [] || ($p['programId'] ?? null) !== null || ($p['departmentId'] !== null && DB::table('programs')->where('department_id', $p['departmentId'])->exists());
    }
}
