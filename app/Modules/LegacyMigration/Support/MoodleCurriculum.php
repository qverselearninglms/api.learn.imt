<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Where a course sits in Moodle's category tree, used by the Courses step
 * when the old portal has no course category (course_assignments) for it.
 *
 * ESUT files every course under Faculty / Department / Level / Semester
 * (e.g. "ODL Programs / Social Sciences / Economics / Level 100 /
 * 1st Semester"), the same structure run.api reads with
 * resolveCourseCategoryContext(). Found live 2026-11-12: GST 111, LAW 112,
 * ECO 182 and others had no old course category, so they were imported at
 * 100 level with 0 units and no programme although Moodle placed them
 * exactly.
 *
 * READ-ONLY on Moodle (mdl_course, mdl_course_categories).
 */
final class MoodleCurriculum
{
    /** @var array<string, array{category: int, summary: ?string}> code key => course */
    private array $courses = [];

    /** @var array<int, array{name: string, parent: int}> */
    private array $categories = [];

    public readonly ?string $unavailable;

    public function __construct(?ConnectionInterface $moodle = null)
    {
        try {
            $moodle ??= DB::connection('moodle');
            foreach ($moodle->table('course_categories')->get(['id', 'name', 'parent']) as $c) {
                $this->categories[(int) $c->id] = ['name' => html_entity_decode((string) $c->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'parent' => (int) $c->parent];
            }
            foreach ($moodle->table('course')->where('id', '>', 1)->orderBy('id')->get(['shortname', 'category', 'summary']) as $c) {
                // Last one wins: the newest course with a code, as MoodleLinksStep does.
                $this->courses[self::key((string) $c->shortname)] = ['category' => (int) $c->category, 'summary' => $c->summary];
            }
            $this->unavailable = null;
        } catch (Throwable $e) {
            $this->unavailable = $e->getMessage();
        }
    }

    /** "ESUT-Eco 114", "eco  114", "ECO114" -> "ECO114"-style compact key. */
    public static function key(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', Str::upper($code));
    }

    /**
     * @return array{level: ?int, semester: ?int, department: ?string, path: string, creditUnits: ?int, categoryIds: list<int>}|null
     */
    public function placement(string $code): ?array
    {
        $course = $this->courses[self::key($code)] ?? null;
        if ($course === null) {
            return null;
        }
        $names = [];
        $ids = [];
        $id = $course['category'];
        for ($hops = 0; $id > 0 && isset($this->categories[$id]) && $hops < 20; $hops++) {
            array_unshift($names, $this->categories[$id]['name']);
            $ids[] = $id;   // nearest first
            $id = $this->categories[$id]['parent'];
        }

        return self::fromPath($names) + ['creditUnits' => self::creditUnits($course['summary']), 'categoryIds' => $ids];
    }

    /**
     * Reads Level and Semester from the category names, and takes the
     * category just above the level as the department.
     *
     * @param array<int, string> $names Root first, e.g. ["ODL Programs", "Social Sciences", "Economics", "Level 100", "1st Semester"].
     * @return array{level: ?int, semester: ?int, department: ?string, path: string}
     */
    public static function fromPath(array $names): array
    {
        $level = null;
        $semester = null;
        $levelIndex = null;
        foreach ($names as $i => $name) {
            $n = Str::lower(trim($name));
            if ($semester === null && str_contains($n, 'semester')) {
                $semester = LegacyValues::semester($n);
            } elseif ($level === null && preg_match('/^(?:level\s*)?([1-9]00)(?:\s*(?:l|level))?$/', $n, $m)) {
                $level = (int) $m[1];
                $levelIndex = $i;
            }
        }
        $department = $levelIndex !== null && $levelIndex > 0 ? trim($names[$levelIndex - 1]) : null;

        return ['level' => $level, 'semester' => $semester, 'department' => $department ?: null, 'path' => implode(' / ', $names)];
    }

    /** "CU:3" in the Moodle course summary (the convention run.api reads), else null. */
    public static function creditUnits(?string $summary): ?int
    {
        if ($summary === null || $summary === '') {
            return null;
        }

        return preg_match('/CU:\s*(\d+)/i', strip_tags($summary), $m) === 1 ? (int) $m[1] : null;
    }

    /** @var array<string, int>|null compact LMS course code => portal course id */
    private static ?array $linked = null;

    /**
     * The portal course already linked (LMS Sync) to the LMS course with this
     * code, whatever the portal course's own code is ("ECO 114" here,
     * "ESUT-ECO 114" in the LMS), so the migration reuses it instead of
     * making a second course, and results find it.
     */
    public static function portalCourseFor(string $code): ?int
    {
        if (self::$linked === null) {
            self::$linked = [];
            foreach (DB::table('moodle_sync_courses as m')->join('course_offerings as o', 'o.id', '=', 'm.course_offering_id')
                ->orderBy('m.id')->get(['m.moodle_short_name', 'o.course_id']) as $r) {
                self::$linked[self::key((string) $r->moodle_short_name)] = (int) $r->course_id;
            }
        }

        return self::$linked[self::key($code)] ?? null;
    }

    public static function forgetLinked(): void
    {
        self::$linked = null;
    }
}
