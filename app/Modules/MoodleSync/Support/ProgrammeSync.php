<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\MoodleSync\Services\MoodleDbReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Portal major programmes and programmes against the LMS category tree
 * (2026-11-13: "the major programs and programs we have in the portal
 * should be in sync with what is on the lms"). The LMS tree is the
 * reference: a major programme owns a root category, a programme is one
 * category below it.
 *
 * Fixes it can apply, each only when safe:
 *   MOVE_STUDENTS  a programme with no LMS category: move each student
 *                  whose LMS courses are all in one programme to that one
 *   DELETE         a programme the old-portal migration created, with no
 *                  LMS category, that nothing uses any more
 *   SET_MAJOR      a programme whose LMS category sits under another major
 *                  programme's root category: move it to that major programme
 * Programmes made by hand are never deleted; mapping an LMS category to a
 * portal programme stays on the Categories screen (auto-map).
 */
final class ProgrammeSync
{
    public const ISSUES = [
        'NOT_IN_LMS' => 'No LMS category is linked to this programme.',
        'LMS_CATEGORY_DELETED' => 'The LMS category this programme was linked to no longer exists in the LMS.',
        'MAJOR_PROGRAMME_DIFFERS' => "The programme's LMS category is under another major programme's root category.",
        'FROM_MIGRATION' => 'Created by the old-portal migration (not made by hand, not from the LMS).',
        'NO_LMS_ROOT' => 'The major programme has no LMS root category set.',
        'LMS_ROOT_MISSING' => "The major programme's LMS root category no longer exists in the LMS.",
        'LMS_PROGRAMME_NOT_IN_PORTAL' => 'An LMS category that looks like a programme is not linked to any portal programme.',
    ];

    public function __construct(
        private readonly MoodleDbReader $moodle,
        private readonly LmsOnlyEnrollments $lmsOnly,
        private readonly StructureUsage $usage,
        private readonly AuditService $audit,
    ) {
    }

    public function report(): array
    {
        $lmsCats = $this->moodle->table('course_categories')->get(['id', 'name', 'parent', 'path', 'coursecount', 'visible'])->keyBy(fn ($c) => (int) $c->id);
        $path = function (?int $id) use ($lmsCats): ?string {
            $c = $id !== null ? $lmsCats->get($id) : null;

            return $c === null ? null : collect(explode('/', (string) $c->path))->filter()
                ->map(fn ($i) => $lmsCats->get((int) $i)?->name ?? "#$i")->implode(' / ');
        };
        $syncCats = MoodleSyncCategory::query()->get();
        $catOfUnit = $syncCats->whereNotNull('academic_unit_id')->keyBy('academic_unit_id');
        $unitOfProgram = DB::table('academic_units')->whereNotNull('program_id')->pluck('id', 'program_id');
        $fromMigration = Schema::hasTable('legacy_run_records')
            ? DB::table('legacy_run_records')->where('new_table', 'programs')->pluck('new_id')->mapWithKeys(fn ($id) => [(int) $id => true])
            : collect();

        $majors = MajorProgram::query()->orderBy('id')->get();
        $majorByRoot = $majors->filter(fn ($m) => $m->moodle_root_category_id)->keyBy(fn ($m) => (int) $m->moodle_root_category_id);
        $majorOfCategory = function (int $catId) use ($lmsCats, $majorByRoot): ?MajorProgram {
            $ids = array_reverse(array_map('intval', array_filter(explode('/', (string) ($lmsCats->get($catId)->path ?? '')))));
            foreach ($ids as $id) {
                if ($majorByRoot->has($id)) {
                    return $majorByRoot->get($id);
                }
            }

            return null;
        };

        $studentCounts = Student::query()->groupBy('program_id')->selectRaw('program_id, count(*) as n')->pluck('n', 'program_id');
        $programs = Program::query()->with('department:id,name')->orderBy('id')->get();

        $majorRows = $majors->map(function (MajorProgram $m) use ($lmsCats, $path, $programs) {
            $root = $m->moodle_root_category_id ? (int) $m->moodle_root_category_id : null;
            $issues = [];
            if ($root === null) {
                $issues[] = 'NO_LMS_ROOT';
            } elseif (! $lmsCats->has($root)) {
                $issues[] = 'LMS_ROOT_MISSING';
            }

            return [
                'id' => $m->id, 'code' => $m->code, 'name' => $m->name, 'active' => (bool) $m->is_active,
                'lmsRootCategoryId' => $root, 'lmsRootPath' => $path($root),
                'programmes' => $programs->where('major_program_id', $m->id)->count(),
                'issues' => $this->issues($issues),
            ];
        })->values()->all();

        $notInLms = [];
        $programmeRows = [];
        foreach ($programs as $p) {
            $unitId = $unitOfProgram->get($p->id);
            $cat = $unitId !== null ? $catOfUnit->get($unitId) : null;
            $catId = $cat !== null ? (int) $cat->moodle_category_id : null;
            $catExists = $catId !== null && $lmsCats->has($catId);
            $issues = [];
            if ($catId === null) {
                $issues[] = 'NOT_IN_LMS';
            } elseif (! $catExists) {
                $issues[] = 'LMS_CATEGORY_DELETED';
            }
            $expected = $catExists ? $majorOfCategory($catId) : null;
            if ($expected !== null && (int) $expected->id !== (int) $p->major_program_id) {
                $issues[] = 'MAJOR_PROGRAMME_DIFFERS';
            }
            if (isset($fromMigration[(int) $p->id])) {
                $issues[] = 'FROM_MIGRATION';
            }
            if (! $catExists) {
                $notInLms[] = $p->id;
            }
            $programmeRows[$p->id] = [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'degreeType' => $p->degree_type,
                'active' => (bool) $p->is_active, 'department' => $p->department?->name,
                'majorProgramId' => $p->major_program_id,
                'majorProgram' => $majors->firstWhere('id', $p->major_program_id)?->name,
                'lmsCategoryId' => $catId, 'lmsCategoryPath' => $catExists ? $path($catId) : null,
                'lmsCourses' => $catExists ? (int) $lmsCats->get($catId)->coursecount : null,
                'expectedMajorProgramId' => $expected?->id, 'expectedMajorProgram' => $expected?->name,
                'students' => (int) ($studentCounts[$p->id] ?? 0),
                'usedBy' => $this->usage->uses('programs', (int) $p->id),
                'issues' => $this->issues($issues),
                'fixes' => [],
            ];
        }

        // Where the students of programmes outside the LMS belong.
        $moves = $this->plannedMoves($notInLms);
        foreach ($programmeRows as $id => &$row) {
            $codes = array_column($row['issues'], 'code');
            if (in_array('MAJOR_PROGRAMME_DIFFERS', $codes, true)) {
                $row['fixes'][] = ['action' => 'SET_MAJOR', 'text' => "Move the programme to major programme \"{$row['expectedMajorProgram']}\" (its LMS category is under that root)."];
            }
            if (! in_array('NOT_IN_LMS', $codes, true) && ! in_array('LMS_CATEGORY_DELETED', $codes, true)) {
                continue;
            }
            $plan = $moves[$id] ?? ['movable' => [], 'reasons' => [], 'stuck' => []];
            $row['studentPlan'] = [
                'movable' => count($plan['movable']),
                'to' => collect($plan['movable'])->countBy(fn ($to) => $programmeRows[$to]['code'] ?? "#$to")->all(),
                'notMovable' => $plan['reasons'],
                'notMovableStudents' => $plan['stuck'],
            ];
            if ($plan['movable'] !== []) {
                $row['fixes'][] = ['action' => 'MOVE_STUDENTS', 'text' => 'Move '.count($plan['movable']).' student(s) to the programme all their LMS courses are in.'];
            }
            $otherUses = array_diff_key($row['usedBy'], ['students.program_id' => 0]);
            $leftAfterMove = $row['students'] - count($plan['movable']);
            // A migration-made programme the LMS does not have, still used by
            // records whose real programme is unknown: when its major programme
            // has exactly one programme in the LMS, everything can go there and
            // the placeholder can go (2026-11-13: "everything on the portal
            // should tally with what is on moodle").
            $lmsSiblings = array_values(array_filter($programmeRows, fn ($r) => (int) $r['id'] !== (int) $id
                && (int) $r['majorProgramId'] === (int) $row['majorProgramId'] && ! in_array((int) $r['id'], $notInLms, true)));
            if (in_array('FROM_MIGRATION', $codes, true) && $row['usedBy'] !== [] && ($otherUses !== [] || $leftAfterMove > 0) && count($lmsSiblings) === 1 && $row['majorProgramId'] !== null) {
                $t = $lmsSiblings[0];
                $row['mergeInto'] = ['id' => $t['id'], 'code' => $t['code'], 'name' => $t['name']];
                $row['fixes'][] = ['action' => 'MERGE_INTO', 'text' => "Move everything that uses it to {$t['code']} ({$t['name']}), the only programme of this major programme in the LMS: "
                    .collect($row['usedBy'])->map(fn ($n, $k) => "$k: $n")->implode(', ').'. Then delete it.'];

                continue;
            }
            if (in_array('FROM_MIGRATION', $codes, true) && $otherUses === [] && $leftAfterMove === 0) {
                $row['fixes'][] = ['action' => 'DELETE', 'text' => 'Delete the programme once it is empty (the migration created it; nothing else uses it).'];
            } elseif ($row['fixes'] === [] || $leftAfterMove > 0 || $otherUses !== []) {
                $row['manual'] = in_array('FROM_MIGRATION', $codes, true)
                    ? 'Created by the migration but still used'.($leftAfterMove > 0 ? " by $leftAfterMove student(s) whose LMS programme is unknown" : '').($otherUses !== [] ? ' ('.collect($otherUses)->map(fn ($n, $k) => "$k: $n")->implode(', ').')' : '').'. Move those, then it can be deleted.'
                    : 'Made by hand: link it to its LMS category on the Categories screen (auto-map), or deactivate it if the LMS has no such programme.';
            }
        }
        unset($row);

        // LMS categories that look like programmes but no portal programme is linked to.
        $lmsOnly = $syncCats->whereNull('academic_unit_id')->where('suggested_type_code', 'PROGRAM')
            ->filter(fn ($c) => $lmsCats->has((int) $c->moodle_category_id))
            ->map(fn ($c) => [
                'lmsCategoryId' => (int) $c->moodle_category_id, 'name' => $c->moodle_category_name,
                'path' => $path((int) $c->moodle_category_id), 'courses' => (int) $lmsCats->get((int) $c->moodle_category_id)->coursecount,
                'majorProgram' => $majorOfCategory((int) $c->moodle_category_id)?->name,
            ])->values()->all();
        $known = $syncCats->pluck('moodle_category_id')->map(fn ($id) => (int) $id)->flip();
        $notPulled = $lmsCats->reject(fn ($c, $id) => $known->has($id))
            ->map(fn ($c, $id) => ['lmsCategoryId' => $id, 'path' => $path($id), 'courses' => (int) $c->coursecount])->values()->all();

        $rows = array_values($programmeRows);

        return [
            'generatedAt' => now()->toISOString(),
            'issues' => self::ISSUES,
            'summary' => [
                'majorPrograms' => count($majorRows),
                'majorProgramsWithIssues' => count(array_filter($majorRows, fn ($m) => $m['issues'] !== [])),
                'programmes' => count($rows),
                'inSync' => count(array_filter($rows, fn ($r) => array_diff(array_column($r['issues'], 'code'), ['FROM_MIGRATION']) === [])),
                'notInLms' => count(array_filter($rows, fn ($r) => in_array('NOT_IN_LMS', array_column($r['issues'], 'code'), true))),
                'lmsCategoryDeleted' => count(array_filter($rows, fn ($r) => in_array('LMS_CATEGORY_DELETED', array_column($r['issues'], 'code'), true))),
                'majorDiffers' => count(array_filter($rows, fn ($r) => in_array('MAJOR_PROGRAMME_DIFFERS', array_column($r['issues'], 'code'), true))),
                'fromMigration' => count(array_filter($rows, fn ($r) => in_array('FROM_MIGRATION', array_column($r['issues'], 'code'), true))),
                'lmsProgrammesNotInPortal' => count($lmsOnly),
                'lmsCategoriesNotPulled' => count($notPulled),
            ],
            'majorPrograms' => $majorRows,
            'programmes' => $rows,
            'lmsProgrammesNotInPortal' => $lmsOnly,
            'lmsCategoriesNotPulled' => $notPulled,
        ];
    }

    /**
     * Applies (or previews) fixes: [{programmeId, action}]. Moves run before
     * deletes, so an emptied programme can go in the same call.
     *
     * @param list<array{programmeId: int, action: string}> $fixes
     */
    public function apply(array $fixes, bool $apply, User $admin): array
    {
        $report = $this->report();
        $rows = collect($report['programmes'])->keyBy('id');
        $order = ['SET_MAJOR' => 0, 'MOVE_STUDENTS' => 1, 'MERGE_INTO' => 2, 'DELETE' => 3];
        usort($fixes, fn ($a, $b) => ($order[$a['action']] ?? 9) <=> ($order[$b['action']] ?? 9));

        $results = [];
        $moves = null;
        foreach ($fixes as $fix) {
            $row = $rows->get((int) $fix['programmeId']);
            $offered = $row !== null && in_array($fix['action'], array_column($row['fixes'], 'action'), true);
            if (! $offered) {
                $results[] = ['programmeId' => $fix['programmeId'], 'action' => $fix['action'], 'status' => 'SKIPPED', 'message' => 'This fix is not offered for this programme any more.'];

                continue;
            }
            $label = "{$row['code']} ({$row['name']})";
            if (! $apply) {
                $text = collect($row['fixes'])->firstWhere('action', $fix['action'])['text'];
                $results[] = ['programmeId' => $row['id'], 'action' => $fix['action'], 'status' => 'PREVIEW', 'message' => "$label: $text"];

                continue;
            }
            try {
                $message = match ($fix['action']) {
                    'SET_MAJOR' => $this->setMajor($row, $admin),
                    'MOVE_STUDENTS' => $this->moveStudents($row['id'], ($moves ??= $this->plannedMoves(array_keys($rows->filter(fn ($r) => in_array('MOVE_STUDENTS', array_column($r['fixes'], 'action'), true))->all())))[$row['id']]['movable'] ?? [], $admin),
                    'DELETE' => $this->delete($row, $admin),
                    'MERGE_INTO' => $this->merge($row, $admin),
                };
                $results[] = ['programmeId' => $row['id'], 'action' => $fix['action'], 'status' => 'DONE', 'message' => "$label: $message"];
            } catch (Throwable $e) {
                $results[] = ['programmeId' => $row['id'], 'action' => $fix['action'], 'status' => 'FAILED', 'message' => "$label: ".$e->getMessage()];
            }
        }

        return ['apply' => $apply, 'results' => $results];
    }

    /**
     * For each programme: the students that can move (student id => target
     * programme id) and why the others cannot.
     *
     * @param list<int> $programmeIds
     * @return array<int, array{movable: array<int, int>, reasons: array<string, int>, stuck: list<array<string, mixed>>}>
     */
    private function plannedMoves(array $programmeIds): array
    {
        if ($programmeIds === []) {
            return [];
        }
        $students = Student::query()->whereIn('program_id', $programmeIds)->get(['id', 'user_id', 'program_id', 'matric_number']);
        $users = DB::table('users')->whereIn('id', $students->pluck('user_id')->all())->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');
        $links = DB::table('moodle_sync_users')->whereIn('user_id', $students->pluck('user_id')->all())->pluck('moodle_user_id', 'user_id');
        $contexts = [];
        $lmsProgrammes = $links->isEmpty() ? [] : $this->lmsOnly->lmsProgrammesOf(
            $links->values()->map(fn ($id) => (int) $id)->unique()->values(), app(\App\Modules\MoodleSync\Services\MoodleRoleResolver::class)->student(), $contexts
        );

        $out = [];
        foreach ($students as $s) {
            $plan = &$out[(int) $s->program_id];
            $plan ??= ['movable' => [], 'reasons' => [], 'stuck' => []];
            $moodleId = $links->get($s->user_id);
            $progs = $moodleId !== null ? ($lmsProgrammes[(int) $moodleId] ?? []) : [];
            $reason = match (true) {
                $moodleId === null => 'no LMS account linked',
                $progs === [] => 'no LMS courses (as a student)',
                count($progs) > 1 => 'LMS courses in several programmes',
                $progs[0] === (int) $s->program_id => 'already in its LMS programme',
                default => null,
            };
            if ($reason === null) {
                $plan['movable'][(int) $s->id] = $progs[0];
            } else {
                $plan['reasons'][$reason] = ($plan['reasons'][$reason] ?? 0) + 1;
                $u = $users->get($s->user_id);
                $plan['stuck'][] = [
                    'studentId' => (int) $s->id,
                    'userId' => (int) $s->user_id,
                    'name' => $u ? trim(($u->first_name ?? '').' '.($u->last_name ?? '')) : null,
                    'email' => $u->email ?? null,
                    'matricNumber' => $s->matric_number,
                    'moodleUserId' => $moodleId !== null ? (int) $moodleId : null,
                    'reason' => $reason,
                ];
            }
            unset($plan);
        }

        return $out;
    }

    /** @param array<int, int> $movable student id => target programme id */
    private function moveStudents(int $programmeId, array $movable, User $admin): string
    {
        $moved = 0;
        DB::transaction(function () use ($programmeId, $movable, $admin, &$moved) {
            foreach ($movable as $studentId => $to) {
                $student = Student::query()->lockForUpdate()->find($studentId);
                if ($student === null || (int) $student->program_id !== $programmeId) {
                    continue;
                }
                $changes = ['program_id' => $to];
                if ($student->current_cohort_id !== null && (int) DB::table('cohorts')->where('id', $student->current_cohort_id)->value('program_id') !== $to) {
                    $changes['current_cohort_id'] = null;
                }
                $student->update($changes);
                $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $student->id,
                    'oldValues' => ['program_id' => $programmeId], 'newValues' => $changes + ['source' => 'PROGRAMME_SYNC']]);
                $moved++;
            }
        });

        return "moved $moved student(s) to their LMS programme.";
    }

    private function setMajor(array $row, User $admin): string
    {
        Program::query()->whereKey($row['id'])->update(['major_program_id' => $row['expectedMajorProgramId']]);
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Program', 'entityId' => $row['id'],
            'oldValues' => ['major_program_id' => $row['majorProgramId']], 'newValues' => ['major_program_id' => $row['expectedMajorProgramId'], 'source' => 'PROGRAMME_SYNC']]);

        return "now under major programme \"{$row['expectedMajorProgram']}\".";
    }

    /**
     * Points every row that uses the programme at the merge target, then
     * deletes it. UPDATE IGNORE leaves a row where the target already has
     * the same one (program_courses is unique per programme and course);
     * those duplicate offerings are removed.
     */
    private function merge(array $row, User $admin): string
    {
        if (! DB::table('legacy_run_records')->where('new_table', 'programs')->where('new_id', $row['id'])->exists()) {
            throw new \RuntimeException('not created by the migration; programmes made by hand are never merged here.');
        }
        $from = (int) $row['id'];
        $to = (int) $row['mergeInto']['id'];
        $moved = [];
        DB::transaction(function () use ($from, $to, &$moved) {
            foreach ($this->usage->referencingColumns('programs') as [$t, $c]) {
                $n = DB::update("UPDATE IGNORE `$t` SET `$c` = ? WHERE `$c` = ?", [$to, $from]);
                if ($n > 0) {
                    $moved["$t.$c"] = $n;
                }
            }
            DB::table('program_courses')->where('program_id', $from)->delete();
        });
        // The migration's id map: whatever pointed at the placeholder now
        // points at the target, so a re-run lands there instead of making
        // the placeholder again.
        $wasDefault = DB::table('legacy_id_map')->where('legacy_table', 'program_key')->where('legacy_id', 'like', 'default:%')
            ->where('new_table', 'programs')->where('new_id', $from)->exists();
        DB::table('legacy_id_map')->where('new_table', 'programs')->where('new_id', $from)->update(['new_id' => $to]);
        if ($wasDefault) {
            \App\Modules\LegacyMigration\Support\DefaultProgramme::pointAt($to);
        }
        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Program', 'entityId' => $from,
            'oldValues' => ['program_id' => $from, 'code' => $row['code']], 'newValues' => ['program_id' => $to, 'moved' => $moved, 'source' => 'PROGRAMME_SYNC_MERGE']]);
        $text = 'moved to '.$row['mergeInto']['code'].' ('.($moved === [] ? 'nothing' : collect($moved)->map(fn ($n, $k) => "$k: $n")->implode(', ')).').';
        try {
            return $text.' '.$this->delete($row, $admin);
        } catch (\RuntimeException $e) {
            return $text.' Not deleted: '.$e->getMessage();
        }
    }

    private function delete(array $row, User $admin): string
    {
        if (! DB::table('legacy_run_records')->where('new_table', 'programs')->where('new_id', $row['id'])->exists()) {
            throw new \RuntimeException('not created by the migration; programmes made by hand are never deleted here.');
        }
        $departmentId = DB::table('programs')->where('id', $row['id'])->value('department_id');
        $kept = $this->usage->deleteIfUnused('programs', (int) $row['id']);
        if ($kept !== null) {
            throw new \RuntimeException("kept: $kept.");
        }
        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Program', 'entityId' => $row['id'],
            'oldValues' => ['code' => $row['code'], 'name' => $row['name']], 'newValues' => ['source' => 'PROGRAMME_SYNC']]);
        $note = 'deleted.';
        // Its department goes too when the migration made it and nothing else uses it.
        if ($departmentId !== null && DB::table('legacy_run_records')->where('new_table', 'departments')->where('new_id', $departmentId)->exists()
            && $this->usage->deleteIfUnused('departments', (int) $departmentId) === null) {
            $note .= " Its department #$departmentId (also from the migration, now unused) was deleted too.";
        }

        return $note;
    }

    /** @param list<string> $codes */
    private function issues(array $codes): array
    {
        return array_map(fn ($c) => ['code' => $c, 'text' => self::ISSUES[$c]], $codes);
    }
}
