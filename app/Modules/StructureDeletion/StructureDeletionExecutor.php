<?php

namespace App\Modules\StructureDeletion;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\InstanceReset\ReferenceGraph;
use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use App\Modules\StructureDeletion\Support\DependencyGroup as G;
use App\Modules\StructureDeletion\Support\Subject;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Smart delete — POST .../delete (API_CONTRACT.md endpoint 2). Everything
 * runs in one transaction: re-validate, then reassignments -> unlinks ->
 * re-parent child structure nodes -> removals (children first) -> the
 * subject -> one audit entry. Any failure rolls the whole thing back.
 *
 * Never calls the LMS: only the portal's local link rows are deleted.
 */
final class StructureDeletionExecutor
{
    public const AUDIT_SOURCE = 'STRUCTURE_SMART_DELETE';

    private const MAX_AUDIT_IDS = 2000;

    public function __construct(
        private readonly SubjectResolver $resolver,
        private readonly ImpactService $impacts,
        private readonly AuditService $audit,
    ) {
    }

    /** @param list<array{key: string, targetId: int}> $reassignments */
    public function execute(User $actor, string $type, int $id, string $impactId, string $confirmation, array $reassignments): array
    {
        $step = 'validate';
        $currentKey = null;

        try {
            return DB::transaction(function () use ($actor, $type, $id, $impactId, $confirmation, $reassignments, &$step, &$currentKey) {
                $subject = $this->resolver->resolve($type, $id, lock: true);
                $tokenCounts = ImpactToken::verify($impactId, $type, $id, (int) $actor->id);

                if (trim($confirmation) !== $subject->name) {
                    throw StructureDeletionException::make('CONFIRMATION_MISMATCH', 'Type the name exactly as shown to confirm.', ['expected' => $subject->name], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                $impact = $this->impacts->compute($subject);
                if ($impact['blockedReason'] !== null) {
                    throw StructureDeletionException::make('DELETE_BLOCKED', $impact['blockedReason'], ['reason' => $impact['blockedReason']]);
                }
                $changed = ImpactToken::changedKeys($tokenCounts, ImpactService::fingerprint($impact));
                if ($changed !== []) {
                    throw StructureDeletionException::make('IMPACT_STALE', 'Records changed since the impact was reviewed. Review it again.', ['changed' => $changed]);
                }

                $targets = $this->validateReassignments($subject, $impact['groups'], $reassignments);

                $snapshot = [];
                $byBucket = [G::REMOVED => [], G::UNLINKED => [], G::REASSIGN => []];
                foreach ($impact['groups'] as $entry) {
                    $byBucket[$entry['group']->bucket][] = $entry;
                    $snapshot[$entry['group']->fingerprintKey()] = ['count' => $entry['count'], 'ids' => $this->ids($entry['group'])];
                }

                $result = ['removed' => [], 'unlinked' => [], 'reassigned' => []];

                // 1. Reassignments (or the optional default).
                $step = 'reassign';
                foreach ($byBucket[G::REASSIGN] as ['group' => $g, 'count' => $n]) {
                    $currentKey = $g->key;
                    $target = $targets[$g->key] ?? null;
                    if ($target !== null) {
                        $g->query()->update([$g->column => $target['id']]);
                        $result['reassigned'][] = ['key' => $g->key, 'label' => $g->label, 'count' => $n, 'targetId' => $target['id'], 'targetName' => $target['name']];
                    } elseif ($g->fallbackValue !== null) {
                        $g->query()->update([$g->column => $g->fallbackValue]);
                        $name = (string) DB::table('academic_units')->where('id', $g->fallbackValue)->value('name');
                        $result['reassigned'][] = ['key' => $g->key, 'label' => $g->label, 'count' => $n, 'targetId' => $g->fallbackValue, 'targetName' => $name];
                    } else {
                        $g->query()->update([$g->column => null]);
                        $result['unlinked'][] = ['key' => $g->key, 'label' => $g->label, 'count' => $n];
                    }
                }
                $currentKey = null;

                // 2. Unlinks.
                $step = 'unlink';
                foreach ($byBucket[G::UNLINKED] as ['group' => $g, 'count' => $n]) {
                    $g->query()->update([$g->column => null]);
                    $result['unlinked'][] = ['key' => $g->key, 'label' => $g->label, 'count' => $n];
                }

                // 3. Re-parent nodes under the subject's mirror node(s), so the
                //    academic_units.parent_id cascade never takes them along.
                $step = 'reparent';
                $reparented = $this->reparentChildren($subject);

                // 4. Removals, children before parents.
                $step = 'remove';
                $removals = $byBucket[G::REMOVED];
                $order = array_flip(ReferenceGraph::deletionOrder(array_values(array_unique(array_map(fn ($e) => $e['group']->table, $removals)))));
                usort($removals, fn ($a, $b) => $order[$a['group']->table] <=> $order[$b['group']->table]);
                foreach ($removals as ['group' => $g, 'count' => $n]) {
                    if (! $g->noop) {
                        $g->query()->delete();
                    }
                    $result['removed'][] = ['key' => $g->key, 'label' => $g->label, 'count' => $n];
                }

                // 5. The subject itself.
                $step = 'subject';
                DB::table($subject->table)->where('id', $subject->id)->delete();

                $lms = $impact['lms'];
                $this->audit->log([
                    'userId' => $actor->id,
                    'action' => 'DELETE',
                    'entityType' => Str::studly($subject->type),
                    'entityId' => $subject->id,
                    'oldValues' => [
                        'source' => self::AUDIT_SOURCE,
                        'subject' => $subject->row,
                        'mirrorUnitIds' => $subject->mirrorIds,
                        'groups' => $snapshot,
                        'reparentedUnits' => $reparented,
                        'lms' => $lms,
                    ],
                    'newValues' => [
                        'source' => self::AUDIT_SOURCE,
                        'reassignments' => array_map(fn ($t) => ['targetId' => $t['id'], 'targetName' => $t['name']], $targets),
                        'removed' => $result['removed'],
                        'unlinked' => $result['unlinked'],
                        'reassigned' => $result['reassigned'],
                        'lmsUnlinked' => count($lms),
                    ],
                ]);

                Log::info('Structure smart delete', ['type' => $subject->type, 'id' => $subject->id, 'adminId' => $actor->id]);

                return [
                    'deleted' => ['type' => $subject->type, 'id' => $subject->id, 'name' => $subject->name],
                    'removed' => $result['removed'],
                    'unlinked' => $result['unlinked'],
                    'reassigned' => $result['reassigned'],
                    'lmsUnlinked' => count($lms),
                ];
            });
        } catch (StructureDeletionException $e) {
            throw $e;
        } catch (QueryException $e) {
            if ($step === 'reassign' && $currentKey !== null && self::isUniqueViolation($e)) {
                throw StructureDeletionException::make('REASSIGNMENT_CONFLICT', 'The chosen target already has a matching record, so this group cannot be moved there. Nothing was changed.',
                    ['key' => $currentKey, 'message' => $e->getPrevious()?->getMessage() ?? $e->getMessage()]);
            }
            Log::error('Structure smart delete failed', ['type' => $type, 'id' => $id, 'step' => $step, 'key' => $currentKey, 'error' => $e->getMessage()]);

            throw StructureDeletionException::make('DELETE_FAILED', 'The delete failed and was rolled back. Nothing was changed.', ['step' => $step, 'message' => $e->getPrevious()?->getMessage() ?? $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Throwable $e) {
            Log::error('Structure smart delete failed', ['type' => $type, 'id' => $id, 'step' => $step, 'error' => $e->getMessage()]);

            throw StructureDeletionException::make('DELETE_FAILED', 'The delete failed and was rolled back. Nothing was changed.', ['step' => $step, 'message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @param list<array{group: G, count: int}> $groups
     * @param list<array{key: string, targetId: int}> $reassignments
     * @return array<string, array{id: int, name: string, code: string|null}> key => validated target
     */
    private function validateReassignments(Subject $subject, array $groups, array $reassignments): array
    {
        $reassignGroups = [];
        foreach ($groups as ['group' => $g]) {
            if ($g->bucket === G::REASSIGN) {
                $reassignGroups[$g->key] = $g;
            }
        }

        $targets = [];
        foreach ($reassignments as $r) {
            $key = (string) $r['key'];
            $targetId = (int) $r['targetId'];
            $g = $reassignGroups[$key] ?? null;
            if ($g === null) {
                throw StructureDeletionException::make('INVALID_REASSIGNMENT', "\"$key\" is not a group that can be reassigned for this record.", ['key' => $key], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if ($g->targetType === $subject->type && $targetId === $subject->id) {
                throw StructureDeletionException::make('INVALID_REASSIGNMENT', 'A group cannot be reassigned to the record being deleted.', ['key' => $key], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $option = $this->resolver->findOption($g->targetType, $subject, $targetId);
            if ($option === null) {
                throw StructureDeletionException::make('INVALID_REASSIGNMENT', 'The chosen target is not one of the allowed options.', ['key' => $key, 'targetId' => $targetId], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $targets[$key] = $option;
        }

        $missing = [];
        foreach ($reassignGroups as $key => $g) {
            if ($g->required && ! isset($targets[$key])) {
                $missing[] = $key;
            }
        }
        if ($missing !== []) {
            throw StructureDeletionException::make('REASSIGNMENT_REQUIRED', 'Pick a target for every required group.', ['missing' => $missing], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $targets;
    }

    /**
     * Moves every node directly under one of the subject's mirror nodes to
     * where it now belongs: a department/programme node under its (possibly
     * just reassigned) parent record's node, anything else under the
     * removed node's own parent.
     *
     * @return list<array{id: int, from: int, to: int|null}>
     */
    private function reparentChildren(Subject $subject): array
    {
        $mirror = $subject->mirrorIds;
        if ($mirror === []) {
            return [];
        }
        $mirrorSet = array_flip($mirror);
        $parents = DB::table('academic_units')->whereIn('id', $mirror)->pluck('parent_id', 'id')->all();
        $climb = function (?int $p) use ($parents, $mirrorSet): ?int {
            $guard = 0;
            while ($p !== null && isset($mirrorSet[$p]) && $guard++ < 1000) {
                $p = $parents[$p] !== null ? (int) $parents[$p] : null;
            }

            return $p;
        };

        $moved = [];
        foreach (DB::table('academic_units')->whereIn('parent_id', $mirror)->whereNotIn('id', $mirror)->orderBy('id')->get() as $child) {
            $to = $this->expectedParent($child, $subject);
            if ($to === null || isset($mirrorSet[$to]) || $to === (int) $child->id) {
                $to = $climb((int) $child->parent_id);
            }
            DB::table('academic_units')->where('id', $child->id)->update(['parent_id' => $to]);
            $moved[] = ['id' => (int) $child->id, 'from' => (int) $child->parent_id, 'to' => $to];
        }

        return $moved;
    }

    /**
     * Where a node belongs once the subject is gone: a department/programme
     * node under its parent record's node (AcademicUnitMirrorService's
     * placement); for a major programme's children, the node of the major
     * programme their record now belongs to. Null = no opinion.
     */
    private function expectedParent(object $unit, Subject $subject): ?int
    {
        if ($subject->type === 'major_program') {
            foreach (['faculty_id' => 'faculties', 'department_id' => 'departments', 'program_id' => 'programs'] as $col => $table) {
                if ($unit->{$col} !== null) {
                    $mp = DB::table($table)->where('id', $unit->{$col})->value('major_program_id');
                    $p = $mp !== null ? DB::table('academic_units')->where('major_program_id', $mp)->value('id') : null;

                    return $p !== null ? (int) $p : null;
                }
            }

            return null;
        }
        if ($unit->department_id !== null) {
            $d = DB::table('departments')->where('id', $unit->department_id)->first(['faculty_id', 'parent_academic_unit_id']);
            if ($d === null) {
                return null;
            }
            $p = $d->faculty_id !== null ? DB::table('academic_units')->where('faculty_id', $d->faculty_id)->value('id') : $d->parent_academic_unit_id;

            return $p !== null ? (int) $p : null;
        }
        if ($unit->program_id !== null) {
            $pr = DB::table('programs')->where('id', $unit->program_id)->first(['department_id', 'parent_academic_unit_id']);
            if ($pr === null) {
                return null;
            }
            $p = $pr->department_id !== null ? DB::table('academic_units')->where('department_id', $pr->department_id)->value('id') : $pr->parent_academic_unit_id;

            return $p !== null ? (int) $p : null;
        }

        return null;
    }

    /** @return array{ids: list<int>, truncated: bool}|null */
    private function ids(G $g): ?array
    {
        try {
            $ids = $g->query()->orderBy('id')->limit(self::MAX_AUDIT_IDS + 1)->pluck('id')->map(fn ($v) => (int) $v)->all();
        } catch (QueryException) {
            return null;
        }

        return ['ids' => array_slice($ids, 0, self::MAX_AUDIT_IDS), 'truncated' => count($ids) > self::MAX_AUDIT_IDS];
    }

    private static function isUniqueViolation(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];
        $driverCode = (int) ($info[1] ?? 0);

        return $driverCode === 1062 // MySQL ER_DUP_ENTRY
            || (($info[0] ?? null) === '23000' && str_contains(strtolower($e->getMessage()), 'duplicate'))
            || str_contains($e->getMessage(), 'UNIQUE constraint failed'); // SQLite
    }
}
