<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reverts a live legacy migration run: deletes the records it created,
 * newest first, and the id-map rows that point at them (2026-11-12).
 *
 * Which records a run created:
 *  - runs started after revert tracking: legacy_run_records, written by
 *    RunContext::insert() in the same transaction as each insert. Exact.
 *  - older runs: the legacy_id_map rows tagged with the run. Approximate:
 *    it can include a record the run reused instead of created, and miss
 *    one a later run re-mapped. The preview says so.
 *
 * Nothing is deleted while any other row still points at one of these
 * records (a later run's students, a payment made in the app, ...). The
 * revert is then blocked and the preview names each blocker, and the run
 * that created it when it was a migration run. Changes a run made to records
 * that already existed (updates) are not undone.
 */
final class LegacyRunReverter
{
    private const CHUNK = 500;

    /**
     * Rows the import inserts with a parent but never maps. For a run older
     * than revert tracking they are found through their parent instead.
     */
    private const OWNED_UNMAPPED = ['user_roles', 'admission_program_choices', 'application_academic_records'];

    /** Tables a revert must never delete from, whatever the id map says. */
    private const PROTECTED_TABLES = ['roles', 'permissions', 'role_permissions', 'major_programs', 'migrations'];

    /**
     * @return array{runId: int, exact: bool, revertible: bool, reason: ?string, records: array<string, int>, total: int, blockers: list<array{table: string, column: string, references: string, rows: int, createdByRuns: list<int>}>, updatesNotReverted: int}
     */
    public function preview(LegacyMigrationRun $run): array
    {
        $reason = $this->notRevertibleReason($run);
        $exact = (bool) $run->records_tracked;
        if ($reason !== null) {
            return $this->result($run, $exact, $reason, [], []);
        }

        $records = $this->records($run);
        $blockers = $this->blockers($records);

        return $this->result($run, $exact, $blockers === [] ? null : 'Other records still depend on records this run created. Revert or remove them first.', $records, $blockers);
    }

    /** @return array<string, mixed> The preview of what was deleted. */
    public function revert(LegacyMigrationRun $run, User $actor): array
    {
        return DB::transaction(function () use ($run, $actor) {
            $run = LegacyMigrationRun::query()->lockForUpdate()->findOrFail($run->id);
            if (($reason = $this->notRevertibleReason($run)) !== null) {
                throw new HttpException(422, $reason);
            }
            $records = $this->records($run);
            $blockers = $this->blockers($records);
            if ($blockers !== []) {
                throw new HttpException(422, 'Cannot revert run #' . $run->id . ': ' . $this->describe($blockers[0]) . (count($blockers) > 1 ? ' (and ' . (count($blockers) - 1) . ' more).' : '.'));
            }

            // Newest first, so a record goes before anything it points at.
            foreach ($this->deletionBatches($run, $records) as [$table, $ids]) {
                DB::table($table)->whereIn('id', $ids)->delete();
                DB::table('legacy_id_map')->where('new_table', $table)->whereIn('new_id', $ids)->delete();
            }
            DB::table('legacy_id_map')->where('run_id', $run->id)->delete();
            DB::table('legacy_run_records')->where('run_id', $run->id)->delete();

            $summary = ['exact' => (bool) $run->records_tracked, 'records' => array_map('count', $records), 'total' => array_sum(array_map('count', $records))];
            $run->forceFill(['reverted_at' => now(), 'reverted_by' => $actor->id, 'revert_summary' => $summary])->save();

            return $summary;
        });
    }

    public function notRevertibleReason(LegacyMigrationRun $run): ?string
    {
        return match (true) {
            $run->reverted_at !== null => 'This run was already reverted.',
            (bool) $run->dry_run => 'A dry run changed nothing, so there is nothing to revert.',
            $run->isActive() => 'This run is still running. Cancel it or wait for it to finish first.',
            LegacyMigrationRun::query()->whereIn('status', [LegacyMigrationRun::QUEUED, LegacyMigrationRun::RUNNING])->exists() => 'Another run is in progress. Wait for it to finish first.',
            default => null,
        };
    }

    /**
     * Records the run created that still exist, by table.
     *
     * @return array<string, list<int>>
     */
    private function records(LegacyMigrationRun $run): array
    {
        $source = $run->records_tracked
            ? DB::table('legacy_run_records')->where('run_id', $run->id)
            : DB::table('legacy_id_map')->where('run_id', $run->id);

        $byTable = [];
        foreach ($source->select('new_table', 'new_id')->distinct()->get() as $r) {
            if (! in_array($r->new_table, self::PROTECTED_TABLES, true)) {
                $byTable[$r->new_table][] = (int) $r->new_id;
            }
        }

        $existing = [];
        foreach ($byTable as $table => $ids) {
            foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
                foreach (DB::table($table)->whereIn('id', $chunk)->pluck('id') as $id) {
                    $existing[$table][] = (int) $id;
                }
            }
        }
        if (! $run->records_tracked) {
            $existing = $this->withOwnedChildren($existing);
        }
        ksort($existing);

        return $existing;
    }

    /**
     * @param array<string, list<int>> $records
     * @return array<string, list<int>>
     */
    private function withOwnedChildren(array $records): array
    {
        if ($records === []) {
            return $records;
        }
        $fks = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->whereIn('TABLE_NAME', self::OWNED_UNMAPPED)
            ->whereIn('REFERENCED_TABLE_NAME', array_keys($records))
            ->get(['TABLE_NAME as child', 'COLUMN_NAME as col', 'REFERENCED_TABLE_NAME as parent']);
        foreach ($fks as $fk) {
            foreach (array_chunk($records[$fk->parent], self::CHUNK) as $chunk) {
                foreach (DB::table($fk->child)->whereIn($fk->col, $chunk)->pluck('id') as $id) {
                    $records[$fk->child][] = (int) $id;
                }
            }
        }
        foreach (self::OWNED_UNMAPPED as $t) {
            if (isset($records[$t])) {
                $records[$t] = array_values(array_unique($records[$t]));
            }
        }

        return $records;
    }

    /**
     * Rows outside this run's records that point at them through a foreign key.
     *
     * @param array<string, list<int>> $records
     * @return list<array{table: string, column: string, references: string, rows: int, createdByRuns: list<int>}>
     */
    private function blockers(array $records): array
    {
        if ($records === []) {
            return [];
        }
        $fks = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('REFERENCED_TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->whereIn('REFERENCED_TABLE_NAME', array_keys($records))
            ->where('REFERENCED_COLUMN_NAME', 'id')
            ->get(['TABLE_NAME as child', 'COLUMN_NAME as col', 'REFERENCED_TABLE_NAME as parent']);

        $blockers = [];
        foreach ($fks as $fk) {
            $own = array_flip($records[$fk->child] ?? []);
            $rows = 0;
            $ids = [];
            foreach (array_chunk($records[$fk->parent], self::CHUNK) as $chunk) {
                $query = DB::table($fk->child)->whereIn($fk->col, $chunk);
                $hasId = $this->hasIdColumn($fk->child);
                foreach ($hasId ? $query->pluck('id') : $query->pluck($fk->col) as $childId) {
                    if ($hasId && isset($own[(int) $childId])) {
                        continue;   // also created by this run: deleted with it
                    }
                    $rows++;
                    if ($hasId && count($ids) < 2000) {
                        $ids[] = (int) $childId;
                    }
                }
            }
            if ($rows > 0) {
                $runs = $ids === [] ? [] : DB::table('legacy_run_records')->where('new_table', $fk->child)->whereIn('new_id', $ids)->distinct()->orderBy('run_id')->pluck('run_id')->map(fn ($r) => (int) $r)->all();
                if ($runs === [] && $ids !== []) {
                    $runs = DB::table('legacy_id_map')->where('new_table', $fk->child)->whereIn('new_id', $ids)->whereNotNull('run_id')->distinct()->orderBy('run_id')->pluck('run_id')->map(fn ($r) => (int) $r)->all();
                }
                $blockers[] = ['table' => $fk->child, 'column' => $fk->col, 'references' => $fk->parent, 'rows' => $rows, 'createdByRuns' => $runs];
            }
        }

        return $blockers;
    }

    /**
     * [table, ids] batches in reverse creation order, grouping consecutive
     * records of one table.
     *
     * @param array<string, list<int>> $records
     * @return list<array{0: string, 1: list<int>}>
     */
    private function deletionBatches(LegacyMigrationRun $run, array $records): array
    {
        $keep = [];
        foreach ($records as $table => $ids) {
            $keep[$table] = array_flip($ids);
        }
        $ordered = $run->records_tracked
            ? DB::table('legacy_run_records')->where('run_id', $run->id)->orderByDesc('id')->get(['new_table', 'new_id'])
            : DB::table('legacy_id_map')->where('run_id', $run->id)->orderByDesc('id')->get(['new_table', 'new_id']);

        $batches = [];
        $seen = [];
        // Older runs: unmapped owned rows are not in the map's order; they
        // only point at parents, so they go first.
        if (! $run->records_tracked) {
            foreach (self::OWNED_UNMAPPED as $t) {
                foreach (array_chunk($records[$t] ?? [], self::CHUNK) as $chunk) {
                    $batches[] = [$t, $chunk];
                    foreach ($chunk as $id) {
                        $seen[$t][$id] = true;
                    }
                }
            }
        }
        foreach ($ordered as $r) {
            $id = (int) $r->new_id;
            if (! isset($keep[$r->new_table][$id]) || isset($seen[$r->new_table][$id])) {
                continue;
            }
            $seen[$r->new_table][$id] = true;
            $last = array_key_last($batches);
            if ($last !== null && $batches[$last][0] === $r->new_table && count($batches[$last][1]) < self::CHUNK) {
                $batches[$last][1][] = $id;
            } else {
                $batches[] = [$r->new_table, [$id]];
            }
        }

        return $batches;
    }

    private function hasIdColumn(string $table): bool
    {
        static $cache = [];

        return $cache[$table] ??= DB::getSchemaBuilder()->hasColumn($table, 'id');
    }

    private function describe(array $b): string
    {
        return "{$b['rows']} row(s) in {$b['table']}.{$b['column']} still point at {$b['references']} this run created"
            . ($b['createdByRuns'] !== [] ? ' (created by run #' . implode(', #', $b['createdByRuns']) . '; revert that first)' : '');
    }

    /**
     * @param array<string, list<int>> $records
     * @param list<array<string, mixed>> $blockers
     */
    private function result(LegacyMigrationRun $run, bool $exact, ?string $reason, array $records, array $blockers): array
    {
        $counts = array_map('count', $records);
        $updated = 0;
        foreach ((array) ($run->counts ?? []) as $c) {
            $updated += (int) ($c['updated'] ?? 0);
        }

        return [
            'runId' => (int) $run->id,
            'exact' => $exact,
            'revertible' => $reason === null && $counts !== [],
            'reason' => $reason ?? ($counts === [] ? 'This run created nothing that still exists.' : null),
            'records' => $counts,
            'total' => array_sum($counts),
            'blockers' => array_map(fn ($b) => $b + ['message' => $this->describe($b)], $blockers),
            'updatesNotReverted' => $updated,
        ];
    }
}
