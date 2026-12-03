<?php

namespace App\Modules\StructureDeletion;

use App\Modules\InstanceReset\ReferenceGraph;
use App\Modules\StructureDeletion\Support\DependencyGroup as G;
use App\Modules\StructureDeletion\Support\Subject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Smart delete — computes the delete impact of a subject
 * (API_CONTRACT.md endpoint 1): the non-empty dependency groups, the LMS
 * links that become unlinked, warnings, and canDelete/blockedReason.
 */
final class ImpactService
{
    public function __construct(private readonly SubjectResolver $resolver)
    {
    }

    /**
     * @return array{
     *     subject: Subject,
     *     groups: list<array{group: G, count: int}>,
     *     lms: list<array{kind: string, lmsId: int, name: string, detail: string}>,
     *     warnings: list<string>,
     *     blockedReason: string|null,
     *     reparent: int,
     * }
     */
    public function compute(Subject $subject): array
    {
        $groups = [];
        foreach (DependencyCatalogue::for($subject) as $group) {
            $count = $group->query()->count();
            if ($count > 0) {
                $groups[] = ['group' => $group, 'count' => $count];
            }
        }

        $blocked = $subject->blockedReason;
        if ($blocked === null && ($unhandled = $this->unhandledReferences($subject)) !== []) {
            $blocked = 'Other records still point at this ' . SubjectResolver::TYPES[$subject->type]['label'] . ' in a way smart delete does not handle yet ('
                . collect($unhandled)->map(fn ($n, $k) => "$k: $n")->implode(', ') . '). Nothing was changed.';
        }

        $reparent = $subject->mirrorIds === [] ? 0 : DB::table('academic_units')->whereIn('parent_id', $subject->mirrorIds)->whereNotIn('id', $subject->mirrorIds)->count();

        return [
            'subject' => $subject,
            'groups' => $groups,
            'lms' => $this->lms($subject),
            'warnings' => $this->warnings($subject, $groups, $reparent),
            'blockedReason' => $blocked,
            'reparent' => $reparent,
        ];
    }

    /** @return array<string, int> "bucket:key" => count — the token fingerprint input */
    public static function fingerprint(array $impact): array
    {
        $out = [];
        foreach ($impact['groups'] as ['group' => $g, 'count' => $n]) {
            $out[$g->fingerprintKey()] = $n;
        }
        ksort($out);

        return $out;
    }

    /** The response body of GET .../delete-impact (without impactId/expiresAt). */
    public function present(array $impact): array
    {
        /** @var Subject $s */
        $s = $impact['subject'];
        $buckets = [G::REMOVED => [], G::UNLINKED => [], G::REASSIGN => []];

        foreach ($impact['groups'] as ['group' => $g, 'count' => $n]) {
            $item = ['key' => $g->key, 'label' => $g->label, 'count' => $n, 'detail' => $g->detail];
            if ($g->bucket === G::REASSIGN) {
                $item = ['key' => $g->key, 'label' => $g->label, 'count' => $n, 'required' => $g->required, 'targetType' => $g->targetType, 'detail' => $g->detail,
                    'options' => $this->resolver->options($g->targetType, $s)];
            }
            $buckets[$g->bucket][] = $item;
        }

        return [
            'subject' => ['type' => $s->type, 'id' => $s->id, 'name' => $s->name, 'code' => $s->code],
            'confirmationText' => $s->name,
            'canDelete' => $impact['blockedReason'] === null,
            'blockedReason' => $impact['blockedReason'],
            'removed' => $buckets[G::REMOVED],
            'unlinked' => $buckets[G::UNLINKED],
            'reassign' => $buckets[G::REASSIGN],
            'lms' => $impact['lms'],
            'warnings' => $impact['warnings'],
        ];
    }

    /**
     * References to the subject's table that the catalogue doesn't cover —
     * from ReferenceGraph and from the live DB's foreign keys — that still
     * have rows pointing at the subject.
     *
     * @return array<string, int>
     */
    public function unhandledReferences(Subject $s): array
    {
        $covered = array_flip(DependencyCatalogue::coveredKeys($s));
        $candidates = [];
        foreach (ReferenceGraph::edges() as [$child, $col, $parent]) {
            if ($parent === $s->table) {
                $candidates["$child.$col"] = [$child, $col];
            }
        }
        try {
            foreach (DB::select('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?', [$s->table]) as $r) {
                $candidates["{$r->t}.{$r->c}"] = [(string) $r->t, (string) $r->c];
            }
        } catch (Throwable) {
            // Not MySQL (information_schema unavailable): the graph check above still applies.
        }

        $out = [];
        foreach ($candidates as $key => [$table, $column]) {
            if (isset($covered[$key]) || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $n = DB::table($table)->where($column, $s->id)->count();
            if ($n > 0) {
                $out[$key] = $n;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return list<array{kind: string, lmsId: int, name: string, detail: string}> */
    private function lms(Subject $s): array
    {
        $detail = 'Stays on the LMS; no longer linked to the portal.';
        $out = [];

        $unitIds = $s->type === 'academic_unit' ? [$s->id] : $s->mirrorIds;
        if ($unitIds !== []) {
            foreach (DB::table('moodle_sync_categories')->whereIn('academic_unit_id', $unitIds)->orderBy('id')->get(['moodle_category_id', 'moodle_category_name']) as $c) {
                $out[] = ['kind' => 'category', 'lmsId' => (int) $c->moodle_category_id, 'name' => (string) $c->moodle_category_name, 'detail' => $detail];
            }
        }

        $cohortColumn = ['program' => 'program_id', 'level' => 'level_id'][$s->type] ?? null;
        if ($cohortColumn !== null) {
            foreach (DB::table('moodle_sync_cohorts')->where($cohortColumn, $s->id)->whereNotNull('moodle_cohort_id')->orderBy('id')->get(['moodle_cohort_id', 'name']) as $c) {
                $out[] = ['kind' => 'cohort', 'lmsId' => (int) $c->moodle_cohort_id, 'name' => (string) $c->name, 'detail' => $detail];
            }
        }

        if ($s->type === 'major_program' && ($s->row['moodle_root_category_id'] ?? null) !== null) {
            $out[] = ['kind' => 'root_category', 'lmsId' => (int) $s->row['moodle_root_category_id'], 'name' => $s->name, 'detail' => $detail];
        }

        return $out;
    }

    /** @param list<array{group: G, count: int}> $groups @return list<string> */
    private function warnings(Subject $s, array $groups, int $reparent): array
    {
        $out = [];
        if ($reparent > 0) {
            $out[] = "$reparent structure node(s) under this record's node move up to its parent (or under the record they now belong to); nothing under it is deleted.";
        }
        foreach ($groups as ['group' => $g, 'count' => $n]) {
            if ($g->bucket === G::REASSIGN && ! $g->required) {
                $default = $g->fallbackValue === null && $g->fallbackLabel === null ? 'left unassigned' : 'moved to the ' . ($g->fallbackLabel ?? 'default');
                $out[] = "{$g->label}: $n will be $default unless you pick a target.";
            }
            if ($g->key === 'promotion_run_items.program_id') {
                $out[] = "$n promotion run item(s) reference this programme; they move with the students.";
            }
        }

        return $out;
    }
}
