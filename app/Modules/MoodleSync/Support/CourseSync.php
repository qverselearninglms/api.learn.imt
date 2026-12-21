<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Courses vs LMS (2026-11-16: "the courses that are here should be the same
 * with courses in the lms, so the lms would be the source of truth").
 *
 * Every portal course next to the LMS course it is (or should be) linked
 * to, with what differs and a fix:
 *   - LINK         an unlinked portal course whose code matches an LMS course nobody is linked to
 *   - MERGE_INTO   a second portal course for an LMS course another portal course is linked to:
 *                  offerings, enrolments, results... move to that course, then it is deleted
 *   - SYNC_DETAILS a linked course whose code/title/units/level/programme/active differ from the LMS
 *   - DELETE       a course the LMS does not have, with no students, results or grades
 *   - DEACTIVATE   a course the LMS does not have that has history (kept, hidden)
 *   - PULL         an LMS course the portal has no course for
 *
 * Codes match ignoring spaces, punctuation, case and an institution prefix
 * (INSTITUTION_PREFIXES: "IMT-CSC 112" = "IMTCSC112" = "CSC 112"). Two code paths used to make
 * different codes for one LMS course (the LMS pull stripped punctuation, the
 * migration did not), which is where duplicates came from.
 */
final class CourseSync
{
    public const ISSUES = [
        'CODE_DIFFERS' => 'The code differs from the LMS short name.',
        'TITLE_DIFFERS' => 'The title differs from the LMS full name.',
        'UNITS_DIFFER' => 'Credit units differ from "CU:" in the LMS course summary.',
        'LEVEL_DIFFERS' => "The level differs from the LMS course's category.",
        'PROGRAMME_MISSING' => "Not offered by the programme of the LMS course's category.",
        'ACTIVE_DIFFERS' => 'Active here but hidden in the LMS, or the other way round.',
        'LINKED_TO_SEVERAL' => 'Linked to more than one LMS course.',
        'LMS_COURSE_DELETED' => 'Its LMS course no longer exists.',
        'DUPLICATE' => 'Another portal course is already linked to this LMS course.',
        'NOT_LINKED' => 'Matches an LMS course but is not linked to it.',
        'NOT_IN_LMS' => 'The LMS has no course with this code.',
        'FROM_MIGRATION' => 'Created by the old-portal migration.',
    ];

    /** Rows here are curriculum links; a duplicate of one the target already has is simply removed. */
    private const DROP_DUPLICATES = ['program_courses', 'course_prerequisites'];

    public function __construct(
        private readonly MoodleDbReader $moodle,
        private readonly MoodleSyncService $sync,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * Prefixes an LMS short name may carry before the course code. Listed, not
     * "any N letters" (2026-12-21): IMT has three letters, and stripping four
     * turned "IMTCSC112" into "SC112". ESUT stays for courses imported earlier.
     */
    public const INSTITUTION_PREFIXES = ['IMT', 'ESUT'];

    public static function key(string $code): string
    {
        $compact = (string) preg_replace('/[^A-Z0-9]/', '', Str::upper($code));

        return (string) preg_replace('/^(?:' . implode('|', self::INSTITUTION_PREFIXES) . ')(?=[A-Z]{2,4}\d)/', '', $compact);
    }

    public function report(): array
    {
        $cats = $this->moodle->table('course_categories')->get(['id', 'name', 'parent', 'path'])->keyBy(fn ($c) => (int) $c->id);
        $path = fn (int $id) => collect(explode('/', (string) ($cats->get($id)->path ?? '')))->filter()
            ->map(fn ($i) => $cats->get((int) $i)?->name ?? "#$i")->implode(' / ');

        $contexts = [];
        $lms = $this->moodle->table('course')->where('id', '>', 1)->orderBy('id')->get(['id', 'shortname', 'fullname', 'category', 'visible', 'summary'])
            ->map(function ($c) use ($path, &$contexts) {
                $cat = (int) $c->category;
                $contexts[$cat] ??= $this->sync->resolveCourseCategoryContext($cat);
                $cu = preg_match('/CU:\s*(\d+)/i', strip_tags((string) $c->summary), $m) === 1 ? (int) $m[1] : null;

                return [
                    'id' => (int) $c->id, 'shortname' => (string) $c->shortname, 'fullname' => (string) $c->fullname,
                    'categoryId' => $cat, 'path' => $path($cat), 'visible' => (bool) $c->visible, 'creditUnits' => $cu,
                    'programId' => $contexts[$cat]['programId'], 'levelId' => $contexts[$cat]['levelId'],
                ];
            })->keyBy('id');
        $lmsByKey = $lms->groupBy(fn ($c) => self::key($c['shortname']));

        // portal course id => linked LMS course ids
        $links = DB::table('moodle_sync_courses as m')->join('course_offerings as o', 'o.id', '=', 'm.course_offering_id')
            ->get(['o.course_id', 'm.moodle_course_id'])->groupBy('course_id')
            ->map(fn ($g) => $g->pluck('moodle_course_id')->map(fn ($i) => (int) $i)->unique()->values()->all());
        $linkedTo = [];   // LMS course id => portal course id
        foreach ($links as $courseId => $ids) {
            foreach ($ids as $id) {
                $linkedTo[$id] = (int) $courseId;
            }
        }

        $courses = DB::table('courses')->leftJoin('levels', 'levels.id', '=', 'courses.level_id')->orderBy('courses.id')
            ->get(['courses.id', 'courses.code', 'courses.title', 'courses.credit_units', 'courses.level_id', 'levels.name as level', 'courses.is_active', 'courses.owning_department_id']);
        $programmes = DB::table('program_courses as pc')->join('programs as p', 'p.id', '=', 'pc.program_id')
            ->get(['pc.course_id', 'p.id', 'p.code'])->groupBy('course_id');
        $programCodes = DB::table('programs')->pluck('code', 'id');
        $levelNames = DB::table('levels')->pluck('name', 'id');
        $fromMigration = Schema::hasTable('legacy_run_records')
            ? DB::table('legacy_run_records')->where('new_table', 'courses')->pluck('new_id')->mapWithKeys(fn ($i) => [(int) $i => true])
            : collect();
        $history = $this->history();

        // An LMS course nobody is linked to but several portal courses match:
        // the one with the most history is linked, the others merge into it.
        $candidate = [];
        foreach ($courses as $c) {
            if (isset($links[$c->id])) {
                continue;
            }
            foreach ($lmsByKey->get(self::key((string) $c->code), collect()) as $m) {
                if (! isset($linkedTo[$m['id']])) {
                    $best = $candidate[$m['id']] ?? null;
                    if ($best === null || ($history[$c->id]['total'] ?? 0) > ($history[$best]['total'] ?? 0)) {
                        $candidate[$m['id']] = (int) $c->id;
                    }
                }
            }
        }

        $rows = [];
        foreach ($courses as $c) {
            $id = (int) $c->id;
            $mine = $programmes->get($id, collect());
            $row = [
                'id' => $id, 'code' => $c->code, 'title' => $c->title, 'creditUnits' => (int) $c->credit_units,
                'level' => $c->level, 'active' => (bool) $c->is_active,
                'programmes' => $mine->pluck('code')->values()->all(),
                'history' => $history[$id] ?? ['students' => 0, 'results' => 0, 'total' => 0],
                'lms' => null, 'issues' => [], 'fixes' => [], 'manual' => null, 'target' => null,
            ];
            $issues = [];
            if (isset($fromMigration[$id])) {
                $issues[] = 'FROM_MIGRATION';
            }
            $linked = $links[$id] ?? [];
            $existing = array_values(array_filter($linked, fn ($i) => $lms->has($i)));

            if ($existing !== []) {
                $m = $lms->get($existing[0]);
                $row['lms'] = $m;
                if (count($linked) > 1) {
                    $issues[] = 'LINKED_TO_SEVERAL';
                    $row['manual'] = 'Linked to LMS courses '.implode(', ', $linked).'. Unlink the wrong one on LMS Sync > Courses.';
                }
                $diff = $this->differences($c, $m, $mine->pluck('id')->map(fn ($i) => (int) $i)->all());
                $issues = array_merge($issues, array_keys($diff));
                if ($diff !== []) {
                    $row['changes'] = array_map(fn ($d) => $d + [
                        'fromText' => $d['field'] === 'level_id' ? ($levelNames[$d['from']] ?? null) : ($d['field'] === 'program' ? null : $d['from']),
                        'toText' => $d['field'] === 'level_id' ? ($levelNames[$d['to']] ?? null) : ($d['field'] === 'program' ? ($programCodes[$d['to']] ?? "#{$d['to']}") : $d['to']),
                    ], array_values($diff));
                    $row['fixes'][] = ['action' => 'SYNC_DETAILS', 'text' => 'Copy from the LMS: '.collect($row['changes'])->map(fn ($d) => $d['field'] === 'program' ? "add to programme {$d['toText']}" : "{$d['field']} \"{$d['fromText']}\" -> \"{$d['toText']}\"")->implode('; ').'.'];
                }
            } else {
                if ($linked !== []) {
                    $issues[] = 'LMS_COURSE_DELETED';
                }
                $matches = $lmsByKey->get(self::key((string) $c->code), collect());
                $owner = $matches->first(fn ($m) => isset($linkedTo[$m['id']]) && $linkedTo[$m['id']] !== $id);
                $free = $matches->first(fn ($m) => ! isset($linkedTo[$m['id']]));
                if ($owner !== null) {
                    $t = $courses->firstWhere('id', $linkedTo[$owner['id']]);
                    $issues[] = 'DUPLICATE';
                    $row['lms'] = $owner;
                    $row['target'] = ['id' => (int) $t->id, 'code' => $t->code, 'title' => $t->title];
                    $row['fixes'][] = ['action' => 'MERGE_INTO', 'text' => "Move everything to {$t->code} (#{$t->id}, linked to LMS course {$owner['shortname']}), then delete this course."];
                } elseif ($free !== null && ($candidate[$free['id']] ?? null) === $id) {
                    $issues[] = 'NOT_LINKED';
                    $row['lms'] = $free;
                    $row['fixes'][] = ['action' => 'LINK', 'text' => "Link to LMS course {$free['shortname']} (#{$free['id']}), then copy its details."];
                } elseif ($free !== null && isset($candidate[$free['id']])) {
                    $t = $courses->firstWhere('id', $candidate[$free['id']]);
                    $issues[] = 'DUPLICATE';
                    $row['lms'] = $free;
                    $row['target'] = ['id' => (int) $t->id, 'code' => $t->code, 'title' => $t->title];
                    $row['fixes'][] = ['action' => 'MERGE_INTO', 'text' => "Same LMS course as {$t->code} (#{$t->id}), which is linked first: move everything to it, then delete this course."];
                } else {
                    $issues[] = 'NOT_IN_LMS';
                    if ($row['history']['total'] === 0) {
                        $row['fixes'][] = ['action' => 'DELETE', 'text' => 'Delete: the LMS has no such course and no student, result or grade uses it.'];
                    } else {
                        if ($row['active']) {
                            $row['fixes'][] = ['action' => 'DEACTIVATE', 'text' => 'Deactivate (kept for its history, hidden from registration).'];
                        }
                        $row['manual'] = "Has {$row['history']['students']} enrolment(s) and {$row['history']['results']} result(s), so it is not deleted. If the LMS should have it, create it in the LMS with this code, then check again: it will be linked.";
                    }
                }
            }
            $row['issues'] = array_map(fn ($code) => ['code' => $code, 'text' => self::ISSUES[$code]], $issues);
            $rows[] = $row;
        }

        $matchedLms = collect($rows)->pluck('lms.id')->filter()->flip();
        $lmsOnly = $lms->reject(fn ($m) => isset($linkedTo[$m['id']]) || $matchedLms->has($m['id']))
            ->map(fn ($m) => $m + ['sameCode' => $lmsByKey->get(self::key($m['shortname']))->count() > 1])->values()->all();

        $has = fn ($r, $code) => in_array($code, array_column($r['issues'], 'code'), true);

        return [
            'generatedAt' => now()->toISOString(),
            'issues' => self::ISSUES,
            'summary' => [
                'lmsCourses' => $lms->count(),
                'portalCourses' => count($rows),
                'inSync' => count(array_filter($rows, fn ($r) => array_diff(array_column($r['issues'], 'code'), ['FROM_MIGRATION']) === [])),
                'detailsDiffer' => count(array_filter($rows, fn ($r) => in_array('SYNC_DETAILS', array_column($r['fixes'], 'action'), true))),
                'duplicates' => count(array_filter($rows, fn ($r) => $has($r, 'DUPLICATE'))),
                'notLinked' => count(array_filter($rows, fn ($r) => $has($r, 'NOT_LINKED'))),
                'notInLms' => count(array_filter($rows, fn ($r) => $has($r, 'NOT_IN_LMS'))),
                'lmsNotInPortal' => count($lmsOnly),
            ],
            'courses' => $rows,
            'lmsNotInPortal' => $lmsOnly,
        ];
    }

    /**
     * @param list<array{courseId?: int, moodleCourseId?: int, action: string}> $fixes
     */
    public function apply(array $fixes, bool $apply, User $admin): array
    {
        $order = ['PULL' => 0, 'LINK' => 1, 'MERGE_INTO' => 2, 'SYNC_DETAILS' => 3, 'DEACTIVATE' => 4, 'DELETE' => 5];
        usort($fixes, fn ($a, $b) => ($order[$a['action']] ?? 9) <=> ($order[$b['action']] ?? 9));
        $results = [];
        $report = $this->report();

        foreach ($fixes as $i => $fix) {
            // LINK changes what later rows see (a merge target, details to copy).
            if ($i > 0 && $apply && in_array($fix['action'], ['MERGE_INTO', 'SYNC_DETAILS'], true) && in_array($fixes[$i - 1]['action'], ['PULL', 'LINK'], true)) {
                $report = $this->report();
            }
            $result = ['courseId' => $fix['courseId'] ?? null, 'moodleCourseId' => $fix['moodleCourseId'] ?? null, 'action' => $fix['action']];
            try {
                if ($fix['action'] === 'PULL') {
                    $m = collect($report['lmsNotInPortal'])->firstWhere('id', (int) ($fix['moodleCourseId'] ?? 0));
                    if ($m === null) {
                        $results[] = $result + ['status' => 'SKIPPED', 'message' => 'This LMS course is not missing from the portal any more.'];

                        continue;
                    }
                    if (! $apply) {
                        $results[] = $result + ['status' => 'PREVIEW', 'message' => "Pull LMS course {$m['shortname']} ({$m['fullname']}) into the portal."];

                        continue;
                    }
                    $r = $this->sync->pullCourse($m['id'], $admin);
                    $results[] = $result + (isset($r['error']) ? ['status' => 'FAILED', 'message' => $r['error']] : ['status' => 'DONE', 'message' => "Pulled {$m['shortname']}."]);

                    continue;
                }

                $row = collect($report['courses'])->firstWhere('id', (int) ($fix['courseId'] ?? 0));
                $offered = $row !== null ? collect($row['fixes'])->firstWhere('action', $fix['action']) : null;
                if ($offered === null) {
                    $results[] = $result + ['status' => 'SKIPPED', 'message' => 'This fix is not offered for this course any more.'];

                    continue;
                }
                $label = "{$row['code']} (#{$row['id']})";
                if (! $apply) {
                    $results[] = $result + ['status' => 'PREVIEW', 'message' => "$label: {$offered['text']}"];

                    continue;
                }
                $message = match ($fix['action']) {
                    'LINK' => $this->link($row, $admin),
                    'MERGE_INTO' => $this->merge($row, $admin),
                    'SYNC_DETAILS' => $this->syncDetails($row, $admin),
                    'DEACTIVATE' => $this->deactivate($row, $admin),
                    'DELETE' => $this->delete($row, $admin),
                };
                $results[] = $result + ['status' => 'DONE', 'message' => "$label: $message"];
            } catch (Throwable $e) {
                $results[] = $result + ['status' => 'FAILED', 'message' => (isset($row['code']) ? "{$row['code']}: " : '').$e->getMessage()];
            }
        }

        return ['apply' => $apply, 'results' => $results];
    }

    // ------------------------------------------------------------------ fixes

    private function link(array $row, User $admin): string
    {
        $this->sync->linkExistingCourse($row['id'], $row['lms']['id']);
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Course', 'entityId' => $row['id'],
            'newValues' => ['moodleCourseId' => $row['lms']['id'], 'source' => 'COURSE_SYNC_LINK']]);
        $note = "linked to LMS course {$row['lms']['shortname']}.";
        // Copy the LMS details straight away.
        $fresh = collect($this->report()['courses'])->firstWhere('id', $row['id']);
        if ($fresh !== null && collect($fresh['fixes'])->contains('action', 'SYNC_DETAILS')) {
            $note .= ' '.$this->syncDetails($fresh, $admin);
        }

        return $note;
    }

    private function syncDetails(array $row, User $admin): string
    {
        $changes = [];
        $added = [];
        foreach ($row['changes'] ?? [] as $d) {
            if ($d['field'] === 'program') {
                DB::table('program_courses')->insertOrIgnore(['program_id' => $d['to'], 'course_id' => $row['id'], 'is_required' => true]);
                $added[] = $d['toText'];
            } else {
                $changes[$d['field']] = $d['to'];
            }
        }
        if (isset($changes['code']) && DB::table('courses')->where('code', $changes['code'])->where('id', '!=', $row['id'])->exists()) {
            unset($changes['code']);
            $kept = ' Code kept: another course already has the LMS code.';
        }
        if ($changes !== []) {
            DB::table('courses')->where('id', $row['id'])->update($changes + ['updated_at' => now()]);
        }
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Course', 'entityId' => $row['id'],
            'oldValues' => collect($row['changes'] ?? [])->mapWithKeys(fn ($d) => [$d['field'] => $d['from']])->all(),
            'newValues' => $changes + ['programmesAdded' => $added, 'source' => 'COURSE_SYNC']]);

        return 'copied from the LMS ('.implode(', ', array_merge(array_keys($changes), $added === [] ? [] : ['programme '.implode(', ', $added)])).').'.($kept ?? '');
    }

    /**
     * Moves everything from the duplicate to the target course, then
     * deletes the duplicate. Offerings in the same semester merge (their
     * enrolments, results, schedules... move); a row the target already has
     * (a student enrolled in both) stays behind, and then the duplicate is
     * kept and named so nothing is lost.
     */
    private function merge(array $row, User $admin): string
    {
        $from = $row['id'];
        $to = (int) $row['target']['id'];
        $moved = [];
        $left = [];
        DB::transaction(function () use ($from, $to, &$moved, &$left) {
            $offeringRefs = $this->refs('course_offerings');
            foreach (DB::table('course_offerings')->where('course_id', $from)->get(['id', 'semester_id']) as $o) {
                $target = DB::table('course_offerings')->where('course_id', $to)->where('semester_id', $o->semester_id)->value('id');
                if ($target === null) {
                    DB::table('course_offerings')->where('id', $o->id)->update(['course_id' => $to]);
                    $moved['course_offerings'] = ($moved['course_offerings'] ?? 0) + 1;
                    $this->remap('course_offerings', (int) $o->id, (int) $o->id);

                    continue;
                }
                foreach ($offeringRefs as [$t, $c]) {
                    $n = DB::update("UPDATE IGNORE `$t` SET `$c` = ? WHERE `$c` = ?", [$target, $o->id]);
                    if ($n > 0) {
                        $moved["$t.$c"] = ($moved["$t.$c"] ?? 0) + $n;
                    }
                }
                $remaining = $this->countRefs($offeringRefs, (int) $o->id);
                if ($remaining === []) {
                    DB::table('course_offerings')->where('id', $o->id)->delete();
                    $this->remap('course_offerings', (int) $o->id, (int) $target);
                } else {
                    $left += $remaining;
                }
            }

            $courseRefs = array_values(array_filter($this->refs('courses'), fn ($r) => $r[0] !== 'course_offerings'));
            foreach ($courseRefs as [$t, $c]) {
                $n = DB::update("UPDATE IGNORE `$t` SET `$c` = ? WHERE `$c` = ?", [$to, $from]);
                if ($n > 0) {
                    $moved["$t.$c"] = ($moved["$t.$c"] ?? 0) + $n;
                }
                if (in_array($t, self::DROP_DUPLICATES, true)) {
                    DB::table($t)->where($c, $from)->delete();
                }
            }
            if (Schema::hasTable('course_prerequisites')) {
                DB::table('course_prerequisites')->whereColumn('course_id', 'prerequisite_id')->delete();
            }
            $this->remap('courses', $from, $to);
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Course', 'entityId' => $from,
            'oldValues' => ['course' => $from, 'code' => $row['code']], 'newValues' => ['course' => $to, 'moved' => $moved, 'source' => 'COURSE_SYNC_MERGE']]);
        $text = "moved to {$row['target']['code']} (".($moved === [] ? 'nothing to move' : collect($moved)->map(fn ($n, $k) => "$k: $n")->implode(', ')).').';
        $remaining = $this->countRefs($this->refs('courses'), $from);
        if ($left !== [] || $remaining !== []) {
            return $text.' Not deleted: these could not move because the target already has the same row - '
                .collect($left + $remaining)->map(fn ($n, $k) => "$k: $n")->implode(', ').'. Check them on the course, then check again.';
        }
        DB::table('courses')->where('id', $from)->delete();
        $this->forgetMigration('courses', $from);

        return $text.' Deleted.';
    }

    private function deactivate(array $row, User $admin): string
    {
        DB::table('courses')->where('id', $row['id'])->update(['is_active' => false, 'updated_at' => now()]);
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Course', 'entityId' => $row['id'],
            'oldValues' => ['is_active' => true], 'newValues' => ['is_active' => false, 'source' => 'COURSE_SYNC']]);

        return 'deactivated.';
    }

    /** Only a course with no students, results or grades; its empty offerings and curriculum links go with it. */
    private function delete(array $row, User $admin): string
    {
        if ($this->history([$row['id']])[$row['id']]['total'] ?? 0) {
            throw new \RuntimeException('it now has students or results; not deleted.');
        }
        DB::transaction(function () use ($row) {
            // Links to LMS courses that no longer exist (LMS_COURSE_DELETED).
            DB::table('moodle_sync_courses')->whereIn('course_offering_id', DB::table('course_offerings')->where('course_id', $row['id'])->select('id'))->delete();
            $offeringRefs = $this->refs('course_offerings');
            foreach (DB::table('course_offerings')->where('course_id', $row['id'])->pluck('id') as $o) {
                $left = array_diff_key($this->countRefs($offeringRefs, (int) $o), array_flip(['moodle_enrollment_drift.course_offering_id']));
                if ($left !== []) {
                    throw new \RuntimeException('offering #'.$o.' is still used ('.collect($left)->map(fn ($n, $k) => "$k: $n")->implode(', ').'); not deleted.');
                }
                DB::table('course_offerings')->where('id', $o)->delete();
            }
            foreach (self::DROP_DUPLICATES as $t) {
                if (Schema::hasTable($t)) {
                    DB::table($t)->where('course_id', $row['id'])->delete();
                }
            }
            DB::table('course_prerequisites')->where('prerequisite_id', $row['id'])->delete();
            $left = $this->countRefs($this->refs('courses'), $row['id']);
            if ($left !== []) {
                throw new \RuntimeException('still used by '.collect($left)->map(fn ($n, $k) => "$k: $n")->implode(', ').'; not deleted.');
            }
            DB::table('courses')->where('id', $row['id'])->delete();
        });
        $this->forgetMigration('courses', $row['id']);
        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Course', 'entityId' => $row['id'],
            'oldValues' => ['code' => $row['code'], 'title' => $row['title']], 'newValues' => ['source' => 'COURSE_SYNC']]);

        return 'deleted.';
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, array{field: string, from: mixed, to: mixed}> issue code => change */
    private function differences(object $c, array $m, array $programIds): array
    {
        $d = [];
        $code = Str::upper(trim((string) preg_replace('/\s+/', ' ', $m['shortname'])));
        if ($code !== '' && strlen($code) <= 15 && $code !== $c->code) {
            $d['CODE_DIFFERS'] = ['field' => 'code', 'from' => $c->code, 'to' => $code];
        }
        $title = trim($m['fullname']);
        if ($title !== '' && mb_substr($title, 0, 200) !== $c->title) {
            $d['TITLE_DIFFERS'] = ['field' => 'title', 'from' => $c->title, 'to' => mb_substr($title, 0, 200)];
        }
        if ($m['creditUnits'] !== null && $m['creditUnits'] !== (int) $c->credit_units) {
            $d['UNITS_DIFFER'] = ['field' => 'credit_units', 'from' => (int) $c->credit_units, 'to' => $m['creditUnits']];
        }
        if ($m['levelId'] !== null && (int) $m['levelId'] !== (int) $c->level_id) {
            $d['LEVEL_DIFFERS'] = ['field' => 'level_id', 'from' => $c->level_id !== null ? (int) $c->level_id : null, 'to' => (int) $m['levelId']];
        }
        if ($m['programId'] !== null && ! in_array((int) $m['programId'], $programIds, true)) {
            $d['PROGRAMME_MISSING'] = ['field' => 'program', 'from' => null, 'to' => (int) $m['programId']];
        }
        if ($m['visible'] !== (bool) $c->is_active) {
            $d['ACTIVE_DIFFERS'] = ['field' => 'is_active', 'from' => (bool) $c->is_active, 'to' => $m['visible']];
        }

        return $d;
    }

    /**
     * Students and results per course (enrolments, grades, result rows on
     * its offerings): what makes a course history that must be kept.
     *
     * @param list<int>|null $only
     * @return array<int, array{students: int, results: int, total: int}>
     */
    private function history(?array $only = null): array
    {
        $out = [];
        $q = fn (string $table, string $col) => DB::table($table)->join('course_offerings as o', 'o.id', '=', "$table.$col")
            ->when($only !== null, fn ($w) => $w->whereIn('o.course_id', $only))
            ->groupBy('o.course_id')->selectRaw('o.course_id as id, count(*) as n')->pluck('n', 'id');
        foreach ($q('student_enrollments', 'offering_id') as $id => $n) {
            $out[$id]['students'] = (int) $n;
        }
        // Grades hang off the course itself (student, course, semester).
        foreach (DB::table('grades')->when($only !== null, fn ($w) => $w->whereIn('course_id', $only))
            ->groupBy('course_id')->selectRaw('course_id as id, count(*) as n')->pluck('n', 'id') as $id => $n) {
            $out[$id]['results'] = (int) $n;
        }
        foreach ($out as $id => $h) {
            $out[$id] = ['students' => $h['students'] ?? 0, 'results' => $h['results'] ?? 0, 'total' => ($h['students'] ?? 0) + ($h['results'] ?? 0)];
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}> */
    private function refs(string $table): array
    {
        return collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?',
            [$table]
        ))->map(fn ($r) => [(string) $r->t, (string) $r->c])->unique(fn ($r) => $r[0].'.'.$r[1])->values()->all();
    }

    /** @param list<array{0: string, 1: string}> $refs  @return array<string, int> */
    private function countRefs(array $refs, int $id): array
    {
        $out = [];
        foreach ($refs as [$t, $c]) {
            $n = DB::table($t)->where($c, $id)->count();
            if ($n > 0) {
                $out["$t.$c"] = $n;
            }
        }

        return $out;
    }

    /** The migration's id map follows the merge, so a re-run reuses the kept row. */
    private function remap(string $table, int $from, int $to): void
    {
        if ($from !== $to && Schema::hasTable('legacy_id_map')) {
            DB::table('legacy_id_map')->where('new_table', $table)->where('new_id', $from)->update(['new_id' => $to]);
        }
    }

    private function forgetMigration(string $table, int $id): void
    {
        foreach (['legacy_run_records', 'legacy_id_map'] as $t) {
            if (Schema::hasTable($t)) {
                DB::table($t)->where('new_table', $table)->where('new_id', $id)->delete();
            }
        }
    }
}
