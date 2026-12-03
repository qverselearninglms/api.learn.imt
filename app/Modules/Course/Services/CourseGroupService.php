<?php

namespace App\Modules\Course\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Course\Course;
use App\Models\Course\CourseGroup;
use App\Models\Course\CourseGroupCategory;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Course groups (2026-11-28): General Studies (GST), Digital Orientation and
 * the like. Courses every programme of a major programme takes, kept in a
 * Moodle category of their own instead of under a faculty and department.
 *
 * A group is made from a Moodle category. Its sub-categories give the level
 * and semester, read from their names ("GST 100 LEVEL" = 100 level,
 * "GST 100 1ST SM" = first semester) or set by an admin. sync() then, for
 * every Moodle course in the group's categories:
 *  - finds or makes the portal course (code = Moodle short name, type
 *    GENERAL, the group, level and curriculum semester);
 *  - puts it on the curriculum of every programme of the group's major
 *    programme as a compulsory course (program_courses.course_group_id), so
 *    registration, enrolment, carryovers, results and offerings work as for
 *    any course; rows for courses that left the group are removed;
 *  - makes its offerings for every session that hasn't ended
 *    (CurriculumOfferingService) and links them to the Moodle course.
 * Runs from the LMS sync screen and daily (courses:sync-course-groups).
 *
 * The group's categories are left out of the automatic category mapping and
 * of course pulls, so they never become a faculty, department or programme.
 */
class CourseGroupService
{
    public function __construct(
        private readonly MoodleDbReader $moodleDb,
        private readonly AuditService $audit,
    ) {}

    /** Moodle category ids that belong to a course group (and so are never academic structure). */
    public static function categoryIds(): array
    {
        try {
            return CourseGroupCategory::query()->pluck('moodle_category_id')->map(fn ($id) => (int) $id)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{groups: list<array<string, mixed>>, candidates: list<array<string, mixed>>} */
    public function overview(): array
    {
        $groups = CourseGroup::query()->with(['categories.level', 'majorProgram'])->withCount('courses')->orderBy('name')->get();
        $categories = $this->moodleCategories();
        $courseCounts = $this->moodleCourseCounts();
        $taken = self::categoryIds();
        $mappedToStructure = MoodleSyncCategory::query()->where('needs_mapping', false)->pluck('moodle_category_id')->map(fn ($id) => (int) $id)->all();

        $candidates = $categories
            ->reject(fn ($c) => in_array((int) $c->id, $taken, true) || in_array((int) $c->id, $mappedToStructure, true))
            ->map(fn ($c) => ['moodleCategoryId' => (int) $c->id, 'name' => (string) $c->name, 'path' => $this->pathName($c, $categories)])
            ->sortBy('path')->values()->all();

        return [
            'groups' => $groups->map(fn (CourseGroup $g) => $this->serialize($g, $categories, $courseCounts))->all(),
            'candidates' => $candidates,
        ];
    }

    public function create(int $moodleCategoryId, string $name, string $code, bool $requiredForDirectEntry, ?int $majorProgramId, User $actor): CourseGroup
    {
        $categories = $this->moodleCategories();
        $root = $categories->get($moodleCategoryId);
        abort_if($root === null, Response::HTTP_NOT_FOUND, "Moodle category $moodleCategoryId was not found.");
        abort_if(in_array($moodleCategoryId, self::categoryIds(), true), Response::HTTP_CONFLICT, 'This Moodle category is already in a course group.');
        abort_if(MoodleSyncCategory::query()->where('moodle_category_id', $moodleCategoryId)->where('needs_mapping', false)->exists(),
            Response::HTTP_CONFLICT, 'This Moodle category is mapped to the academic structure (a faculty, department or programme), so it cannot be a course group.');

        $majorProgramId ??= app(MoodleSyncService::class)->resolveCourseCategoryContext((int) $root->parent ?: null)['majorProgramId'];

        $group = DB::transaction(function () use ($moodleCategoryId, $name, $code, $requiredForDirectEntry, $majorProgramId, $actor, $categories) {
            $group = CourseGroup::query()->create([
                'name' => $name, 'code' => strtoupper($code), 'moodle_category_id' => $moodleCategoryId,
                'major_program_id' => $majorProgramId, 'required_for_direct_entry' => $requiredForDirectEntry, 'created_by' => $actor->id,
            ]);
            $this->registerCategories($group, $categories);
            $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'CourseGroup', 'entityId' => $group->id,
                'newValues' => ['name' => $group->name, 'code' => $group->code, 'moodleCategoryId' => $moodleCategoryId, 'majorProgramId' => $majorProgramId]]);

            return $group;
        });

        return $group;
    }

    /** @param  array<string, mixed>  $data  name, code, requiredForDirectEntry, isActive */
    public function update(CourseGroup $group, array $data, User $actor): CourseGroup
    {
        $old = $group->only(['name', 'code', 'required_for_direct_entry', 'required_from_session_id', 'is_active']);
        if (array_key_exists('requiredFromSessionId', $data)) {
            $group->forceFill(['required_from_session_id' => $data['requiredFromSessionId']])->save();
        }
        $group->update(array_filter([
            'name' => $data['name'] ?? null,
            'code' => isset($data['code']) ? strtoupper($data['code']) : null,
            'required_for_direct_entry' => $data['requiredForDirectEntry'] ?? null,
            'is_active' => $data['isActive'] ?? null,
        ], fn ($v) => $v !== null));
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'CourseGroup', 'entityId' => $group->id, 'oldValues' => $old, 'newValues' => $data]);

        return $group;
    }

    public function setCategory(CourseGroup $group, int $moodleCategoryId, ?int $levelId, ?int $termNumber, User $actor): CourseGroupCategory
    {
        $category = $group->categories()->where('moodle_category_id', $moodleCategoryId)->firstOrFail();
        $old = $category->only(['level_id', 'term_number']);
        $category->update(['level_id' => $levelId, 'term_number' => $termNumber]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'CourseGroupCategory', 'entityId' => $category->id,
            'oldValues' => $old, 'newValues' => ['level_id' => $levelId, 'term_number' => $termNumber]]);

        return $category;
    }

    /**
     * @return array{coursesCreated: int, coursesUpdated: int, curriculumAdded: int, curriculumRemoved: int, offeringsCreated: int, linkedToMoodle: int, problems: list<string>}
     */
    public function sync(CourseGroup $group, User $actor): array
    {
        $r = ['coursesCreated' => 0, 'coursesUpdated' => 0, 'curriculumAdded' => 0, 'curriculumRemoved' => 0, 'offeringsCreated' => 0, 'linkedToMoodle' => 0, 'problems' => []];
        $categories = $this->moodleCategories();
        $this->registerCategories($group, $categories);
        $group->load('categories');
        $byMoodleId = $group->categories->keyBy('moodle_category_id');

        $moodleCourses = $this->moodleDb->table('course')->whereIn('category', $byMoodleId->keys()->all())->get(['id', 'category', 'shortname', 'fullname', 'summary', 'visible']);
        $programIds = Program::query()->when($group->major_program_id !== null, fn ($q) => $q->where('major_program_id', $group->major_program_id))->pluck('id');

        $kept = [];
        foreach ($moodleCourses as $mc) {
            [$levelId, $term] = $this->placement((int) $mc->category, $byMoodleId);
            if ($levelId === null || $term === null) {
                $r['problems'][] = "{$mc->shortname}: set the ".($levelId === null ? 'level' : 'semester')." of Moodle category \"{$byMoodleId->get((int) $mc->category)?->name}\".";
                continue;
            }
            try {
                DB::transaction(function () use ($mc, $levelId, $term, $group, $programIds, &$r, &$kept) {
                    [$course, $isNew] = $this->courseFor($mc, $levelId, $term, $group);
                    $r[$isNew ? 'coursesCreated' : 'coursesUpdated']++;
                    $kept[] = $course->id;
                    foreach ($programIds as $programId) {
                        $pc = ProgramCourse::query()->firstOrCreate(['program_id' => $programId, 'course_id' => $course->id], ['is_required' => true, 'course_group_id' => $group->id]);
                        if ($pc->wasRecentlyCreated) {
                            $r['curriculumAdded']++;
                        } elseif ($pc->course_group_id === null) {
                            // Already on this programme's curriculum by hand: now kept by the group, compulsory.
                            $pc->update(['course_group_id' => $group->id, 'is_required' => true]);
                        }
                    }
                });
            } catch (Throwable $e) {
                $r['problems'][] = "{$mc->shortname}: ".$e->getMessage();
                Log::warning('Course group course sync failed', ['groupId' => $group->id, 'moodleCourseId' => $mc->id, 'error' => $e->getMessage()]);
            }
        }

        // Courses that left the group: off the curriculum the group added, out of the group.
        $r['curriculumRemoved'] = ProgramCourse::query()->where('course_group_id', $group->id)->whereNotIn('course_id', $kept ?: [0])->delete();
        Course::query()->where('course_group_id', $group->id)->whereNotIn('id', $kept ?: [0])->update(['course_group_id' => null]);

        // Offerings in every session that hasn't ended, then the Moodle links.
        $offerings = app(CurriculumOfferingService::class);
        $sessions = AcademicSession::query()->where('end_date', '>=', now()->startOfDay())
            ->when($group->major_program_id !== null, fn ($q) => $q->where(fn ($w) => $w->where('major_program_id', $group->major_program_id)->orWhereNull('major_program_id')))
            ->get();
        foreach ($sessions as $session) {
            $made = $offerings->generateForSession($session, $actor, false);
            $r['offeringsCreated'] += (int) ($made['created'] ?? 0);
        }
        foreach ($moodleCourses as $mc) {
            $r['linkedToMoodle'] += $this->linkToMoodle($mc);
        }

        $group->update(['last_synced_at' => now()]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'SYNC', 'entityType' => 'CourseGroup', 'entityId' => $group->id,
            'newValues' => array_merge($r, ['problems' => count($r['problems'])])]);

        return $r;
    }

    // ------------------------------------------------------------------

    /** Adds the root category and every category under it; reads level and semester from new names. */
    private function registerCategories(CourseGroup $group, Collection $categories): void
    {
        $rootId = (int) $group->moodle_category_id;
        foreach ($categories as $c) {
            $path = array_map('intval', array_filter(explode('/', (string) $c->path)));
            if (! in_array($rootId, $path, true)) {
                continue;
            }
            $row = CourseGroupCategory::query()->firstOrNew(['moodle_category_id' => (int) $c->id]);
            if ($row->exists && (int) $row->course_group_id !== (int) $group->id) {
                continue;
            }
            $isNew = ! $row->exists;
            $row->fill(['course_group_id' => $group->id, 'name' => (string) $c->name, 'parent_moodle_category_id' => (int) $c->id === $rootId ? null : ((int) $c->parent ?: null)]);
            if ($isNew) {
                $row->level_id = self::levelIdFromName((string) $c->name);
                $row->term_number = self::termFromName((string) $c->name);
            }
            $row->save();
        }
        // Out of the "needs mapping" list: these are not academic structure.
        MoodleSyncCategory::query()->whereIn('moodle_category_id', self::categoryIds())->where('needs_mapping', true)
            ->update(['needs_mapping' => false, 'sync_error' => null]);
    }

    /** Level and semester for a course: its category's, else the nearest parent category's in the group. */
    private function placement(int $categoryId, Collection $byMoodleId): array
    {
        $levelId = $term = null;
        $hops = 0;
        while (($row = $byMoodleId->get($categoryId)) !== null && $hops++ < 20) {
            $levelId ??= $row->level_id;
            $term ??= $row->term_number;
            if ($row->parent_moodle_category_id === null) {
                break;
            }
            $categoryId = (int) $row->parent_moodle_category_id;
        }

        return [$levelId !== null ? (int) $levelId : null, $term !== null ? (int) $term : null];
    }

    /** @return array{0: Course, 1: bool} the portal course for a Moodle course, and whether it was made now */
    private function courseFor(object $mc, int $levelId, int $term, CourseGroup $group): array
    {
        $linkedOffering = MoodleSyncCourse::query()->where('moodle_course_id', $mc->id)->value('course_offering_id');
        $course = $linkedOffering !== null ? CourseOffering::query()->find($linkedOffering)?->course : null;
        $code = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $mc->shortname)));
        $course ??= Course::query()->where('code', $code)->first();

        $fields = ['course_group_id' => $group->id, 'level_id' => $levelId, 'curriculum_semester' => $term, 'course_type' => 'GENERAL'];
        if ($course !== null) {
            $course->update($fields);

            return [$course, false];
        }

        abort_if(strlen($code) > 15 || $code === '', Response::HTTP_UNPROCESSABLE_ENTITY, "Short name \"{$mc->shortname}\" can't be a course code (at most 15 characters).");

        return [Course::query()->create($fields + [
            'code' => $code,
            'title' => (string) ($mc->fullname ?: $mc->shortname),
            'credit_units' => self::creditUnits((string) ($mc->summary ?? '')),
            'is_active' => (bool) ($mc->visible ?? true),
        ]), true];
    }

    /** Links the course's live offerings to its Moodle course. @return int offerings newly linked */
    private function linkToMoodle(object $mc): int
    {
        $linked = 0;
        $courseId = MoodleSyncCourse::query()->where('moodle_course_id', $mc->id)->join('course_offerings as o', 'o.id', '=', 'moodle_sync_courses.course_offering_id')->value('o.course_id');
        $courseId ??= Course::query()->where('code', strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $mc->shortname))))->value('id');
        if ($courseId === null) {
            return 0;
        }
        $live = CurriculumOfferingService::liveOfferingsOf((int) $courseId);
        if ($live->isEmpty()) {
            return 0;
        }
        if (! MoodleSyncCourse::query()->where('moodle_course_id', $mc->id)->exists()) {
            $first = $live->first(fn (CourseOffering $o) => ! MoodleSyncCourse::query()->where('course_offering_id', $o->id)->exists());
            if ($first === null) {
                return 0;
            }
            MoodleSyncCourse::query()->create([
                'course_offering_id' => $first->id, 'moodle_course_id' => $mc->id, 'moodle_category_id' => $mc->category,
                'moodle_short_name' => (string) $mc->shortname, 'moodle_full_name' => (string) ($mc->fullname ?: $mc->shortname),
                'sync_status' => 'SYNCED', 'sync_direction' => 'PULL', 'last_sync_at' => now(),
            ]);
            $linked++;
        }
        foreach ($live as $offering) {
            $had = MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->whereNotNull('moodle_course_id')->exists();
            if (! $had && MoodleSyncCourse::reuseFor($offering)?->moodle_course_id !== null) {
                $linked++;
            }
        }

        return $linked;
    }

    /** @return Collection<int, object> Moodle categories keyed by id */
    private function moodleCategories(): Collection
    {
        try {
            return $this->moodleDb->table('course_categories')->get(['id', 'name', 'parent', 'path', 'visible'])->keyBy(fn ($c) => (int) $c->id);
        } catch (Throwable $e) {
            abort(Response::HTTP_SERVICE_UNAVAILABLE, "Moodle's database could not be read: ".$e->getMessage());
        }
    }

    /** @return array<int, int> Moodle courses per category */
    private function moodleCourseCounts(): array
    {
        try {
            return $this->moodleDb->table('course')->where('id', '!=', 1)->groupBy('category')->selectRaw('category, count(*) as n')
                ->pluck('n', 'category')->mapWithKeys(fn ($n, $c) => [(int) $c => (int) $n])->all();
        } catch (Throwable) {
            return [];
        }
    }

    private function pathName(object $category, Collection $categories): string
    {
        $names = [];
        foreach (array_filter(explode('/', (string) $category->path)) as $id) {
            $names[] = (string) ($categories->get((int) $id)?->name ?? $id);
        }

        return implode(' › ', $names);
    }

    private function serialize(CourseGroup $g, Collection $categories, array $courseCounts): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'code' => $g->code,
            'moodleCategoryId' => $g->moodle_category_id,
            'moodlePath' => ($root = $categories->get((int) $g->moodle_category_id)) !== null ? $this->pathName($root, $categories) : null,
            'majorProgramId' => $g->major_program_id,
            'majorProgramName' => $g->majorProgram?->name,
            'requiredForDirectEntry' => $g->required_for_direct_entry,
            'requiredFromSessionId' => $g->required_from_session_id,
            'isActive' => $g->is_active,
            'courseCount' => (int) $g->courses_count,
            'lastSyncedAt' => optional($g->last_synced_at)?->toISOString(),
            'categories' => $g->categories->sortBy('id')->values()->map(fn (CourseGroupCategory $c) => [
                'moodleCategoryId' => $c->moodle_category_id,
                'parentMoodleCategoryId' => $c->parent_moodle_category_id,
                'name' => $c->name,
                'levelId' => $c->level_id,
                'levelName' => $c->level?->name,
                'termNumber' => $c->term_number,
                'moodleCourseCount' => $courseCounts[(int) $c->moodle_category_id] ?? 0,
            ])->all(),
        ];
    }

    /** "GST 100 LEVEL", "GST 100 1ST SM" → the 100 level. */
    public static function levelIdFromName(string $name): ?int
    {
        if (! preg_match('/\b([1-9]00)\b/', $name, $m)) {
            return null;
        }
        $id = Level::query()->where('numeric_value', (int) $m[1])->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** "1ST SM", "First Semester" → 1; "2ND SM" → 2; "3RD" → 3. */
    public static function termFromName(string $name): ?int
    {
        $n = strtolower($name);
        foreach ([1 => '/\b(1st|first)\b/', 2 => '/\b(2nd|second)\b/', 3 => '/\b(3rd|third)\b/'] as $term => $pattern) {
            if (preg_match($pattern, $n)) {
                return $term;
            }
        }

        return null;
    }

    /** Credit units from a Moodle course summary ("3 CU", "2 credit units"), else 2. */
    public static function creditUnits(string $summary): int
    {
        return preg_match('/(\d{1,2})\s*(?:cu\b|credit|units?\b)/i', strip_tags($summary), $m) ? (int) $m[1] : 2;
    }
}
