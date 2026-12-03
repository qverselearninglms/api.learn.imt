<?php

namespace App\Modules\InstanceReset\Jobs;

use App\Models\InstanceReset\InstanceResetRun;
use App\Models\InstanceReset\InstanceResetRunStep;
use App\Models\InstanceReset\InstanceResetState;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\InstanceReset\ClosureResolver;
use App\Modules\InstanceReset\InstanceResetMoodleService;
use App\Modules\InstanceReset\ReferenceGraph;
use App\Modules\InstanceReset\ResetCatalogue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Instance reset (proposal, 2026-10-05) — BACKEND_HANDOFF.md §2.3's 7
 * phases. Dispatched via ->afterResponse() (the same deferral pattern this
 * codebase already uses for every other "don't block the HTTP response on
 * a slow external call" job — MoodleReconcileService, EnrollmentDriftService,
 * CourseService::assignLecturer() — see their own docblocks) rather than a
 * true separate queue worker: this deployment's QUEUE_CONNECTION is sync,
 * so ->afterResponse() is the real, working mechanism here, not a true
 * background queue. For a clear-all on a large template this means the
 * 202 response itself returns promptly, but the PHP process stays alive
 * running this job afterward — acceptable for an operator-run, one-time
 * launch step (not a student-facing request), unlike the spec's own
 * "dedicated multi-hour queue worker" assumption (BACKEND_HANDOFF.md
 * §10.1 Q18) which this deployment doesn't have configured. Revisit if a
 * true queue connection is ever configured.
 */
class InstanceResetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 10800; // 3 hours

    /** @var list<string> for the delete-phase log */
    private array $truncated = [];

    /** @var list<string> */
    private array $rowDeleted = [];

    /** @var list<string> */
    private array $skipped = [];

    public function __construct(private readonly int $runId)
    {
    }

    public function handle(ClosureResolver $resolver, InstanceResetMoodleService $moodle, AuditService $audit): void
    {
        /** @var InstanceResetRun|null $run */
        $run = InstanceResetRun::query()->find($this->runId);
        if ($run === null) {
            return;
        }

        $run->update(['status' => 'running', 'running_at' => now(), 'heartbeat_at' => now()]);

        try {
            // A catalogue that lists a protected table to be cleared never runs.
            try {
                ResetCatalogue::assertConsistent();
            } catch (\LogicException $e) {
                $this->fail($run, 'CATALOGUE_INVALID', $e->getMessage() . ' Nothing was deleted.');

                return;
            }

            // Phase 0: re-check guards at start (survivor set may have
            // changed between preview and now - API_CONTRACTS.md §6.1's
            // own "re-check no active run" note, extended to survivors).
            $freshSurvivors = $resolver->survivorUserIds();
            if ($freshSurvivors === [] || ! in_array($run->started_by_user_id, $freshSurvivors, true)) {
                $this->fail($run, 'NO_SURVIVORS', 'The survivor set changed before this run started - no super_admin account (or not the one who started it) would remain. Nothing was deleted.');

                return;
            }

            $closure = $resolver->resolveGroups($run->resolved_groups);
            $tables = $closure['tables'];
            $run->update(['total_rows' => $this->countTotal($resolver, $tables, $closure['resolvedGroups']), 'survivor_user_ids' => $freshSurvivors]);

            $this->createSteps($run, $tables, $closure['resolvedGroups']);

            // Phase 1: backup.
            $backup = $this->backup($run);
            if ($backup === null) {
                $this->fail($run, 'BACKUP_FAILED', 'The pre-run database backup failed. Nothing was deleted.');

                return;
            }
            $run->update(['backup_ref' => $backup['ref'], 'backup_bytes' => $backup['bytes'], 'backup_sha256' => $backup['sha256']]);

            // Protected tables are counted now and checked after the delete phase.
            $protectedBefore = $this->protectedSnapshot();

            // Phase 2: Moodle, before the mapping tables themselves are deleted.
            $moodleFailed = false;
            if (in_array('moodle_sync_enrollments', $tables, true) || in_array('moodle_sync_categories', $tables, true)) {
                $moodleFailed = $this->runMoodlePhase($run, $moodle);
            }

            // Phase 3: fix-ups (NULL columns, self-reference columns, actor re-points) for surviving rows.
            $this->runFixups($run, $tables, $closure['resolvedGroups']);

            // Phase 4: delete.
            $deleteFailed = $this->runDeletePhase($run, $resolver, $tables, $closure['resolvedGroups']);

            $changed = $this->protectedChanges($protectedBefore, $this->protectedSnapshot());
            $this->logSummary($run, $tables, $changed);
            if ($changed !== []) {
                $run->update(['status' => 'failed', 'error_code' => 'PROTECTED_CHANGED', 'error' => 'Protected tables changed during the reset, which must never happen: ' . implode('; ', $changed) . '. Restore them from backup ' . $run->backup_ref . '.', 'finished_at' => now()]);
                $this->finish($run, $audit);

                return;
            }

            if ($deleteFailed) {
                $run->update(['status' => 'failed', 'error_code' => 'TABLE_FAILED', 'error' => 'A table failed to clear - see its step for detail. Tables before it were cleared; fix the cause and run again.', 'finished_at' => now()]);
                $this->finish($run, $audit);

                return;
            }

            // No re-seed phase since 2026-11-19: the configuration a reset
            // used to clear and re-seed is protected and never cleared.

            // Phase 7: finish.
            if ($moodleFailed) {
                $skipped = $run->steps()->where('phase', 'moodle')->where('status', 'skipped')->count();
                $run->update(['status' => 'partially_failed', 'error_code' => 'MOODLE_PARTIAL', 'error' => "Moodle was unreachable or a step failed: {$skipped} Moodle steps were skipped or incomplete. The portal was cleared.", 'finished_at' => now()]);
            } else {
                $run->update(['status' => 'completed', 'finished_at' => now()]);
            }

            $this->finish($run, $audit);
        } catch (Throwable $e) {
            Log::error('Instance reset run crashed', ['runId' => $run->id, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $run->update(['status' => 'failed', 'error_code' => 'WORKER_LOST', 'error' => 'The reset run failed unexpectedly: ' . $e->getMessage(), 'finished_at' => now()]);
            $this->finish($run, $audit);
        }
    }

    private function fail(InstanceResetRun $run, string $code, string $message): void
    {
        $run->update(['status' => 'failed', 'error_code' => $code, 'error' => $message, 'finished_at' => now()]);
        InstanceResetState::singleton()->update(['active_run_id' => null]);
    }

    private function finish(InstanceResetRun $run, AuditService $audit): void
    {
        InstanceResetState::singleton()->update(['active_run_id' => null]);

        $audit->log([
            'userId' => $run->started_by_user_id, 'action' => 'INSTANCE_RESET', 'entityType' => 'InstanceResetRun', 'entityId' => $run->id,
            'newValues' => ['requestedGroups' => $run->requested_groups, 'resolvedGroups' => $run->resolved_groups, 'deletedRows' => $run->fresh()->deleted_rows, 'status' => $run->fresh()->status, 'backupRef' => $run->backup_ref],
        ]);

        \Illuminate\Support\Facades\Cache::flush();
    }

    private function countTotal(ClosureResolver $resolver, array $tables, array $resolvedGroups): int
    {
        $total = 0;
        foreach ($tables as $t) {
            $total += $t === 'users' ? count($resolver->usersToDelete($resolvedGroups)) : $resolver->tableRowCount($t);
        }

        return $total;
    }

    private function createSteps(InstanceResetRun $run, array $tables, array $resolvedGroups): void
    {
        $seq = 1;
        $rows = [];

        $touchesMoodle = in_array('moodle_sync_enrollments', $tables, true) || in_array('moodle_sync_categories', $tables, true);
        if ($touchesMoodle) {
            foreach (array_keys(InstanceResetMoodleService::requiredFunctions()) as $target) {
                $rows[] = ['run_id' => $run->id, 'seq' => $seq++, 'group_key' => 'lms', 'target' => $target, 'phase' => 'moodle', 'status' => 'pending', 'total' => 0, 'deleted' => 0];
            }
        }

        foreach ($tables as $t) {
            $rows[] = ['run_id' => $run->id, 'seq' => $seq++, 'group_key' => ResetCatalogue::groupOf($t) ?? '', 'target' => "table:{$t}", 'phase' => 'delete', 'status' => 'pending', 'total' => 0, 'deleted' => 0];
        }

        InstanceResetRunStep::query()->insert($rows);
    }

    /** @return array{ref: string, bytes: int, sha256: string}|null */
    private function backup(InstanceResetRun $run): ?array
    {
        try {
            $disk = config('instance_reset.backup_disk');
            $connection = config('database.default');
            $dbConfig = config("database.connections.{$connection}");
            $fileName = "run-{$run->id}/" . now()->format('Ymd\THis\Z') . '.sql.gz';
            $localPath = storage_path("app/instance-reset/{$fileName}");
            @mkdir(dirname($localPath), 0700, true);

            $dumpCmd = sprintf(
                'mysqldump --single-transaction --quick --routines --triggers --hex-blob --set-gtid-purged=OFF -h%s -P%s -u%s %s %s | gzip > %s',
                escapeshellarg($dbConfig['host']), escapeshellarg((string) $dbConfig['port']), escapeshellarg($dbConfig['username']),
                $dbConfig['password'] !== '' ? '-p' . escapeshellarg($dbConfig['password']) : '',
                escapeshellarg($dbConfig['database']), escapeshellarg($localPath)
            );

            $process = Process::fromShellCommandline($dumpCmd);
            $process->setTimeout(3600);
            $process->run();

            if (! $process->isSuccessful() || ! file_exists($localPath) || filesize($localPath) === 0) {
                Log::error('Instance reset: backup failed', ['runId' => $run->id, 'exitCode' => $process->getExitCode(), 'stderr' => $process->getErrorOutput()]);

                return null;
            }

            $bytes = filesize($localPath);
            $sha256 = hash_file('sha256', $localPath);

            return ['ref' => $fileName, 'bytes' => $bytes, 'sha256' => $sha256];
        } catch (Throwable $e) {
            Log::error('Instance reset: backup threw', ['runId' => $run->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return bool true if anything in the Moodle phase failed or was skipped */
    private function runMoodlePhase(InstanceResetRun $run, InstanceResetMoodleService $moodle): bool
    {
        $info = $moodle->siteInfo();
        $anyIssue = false;

        $steps = [
            'moodle:enrollments' => fn () => $moodle->unenrolAll(),
            'moodle:calendar_events' => fn () => $moodle->deleteCalendarEvents(),
            'moodle:cohort_members' => fn () => $moodle->deleteCohortMembers(),
            'moodle:cohorts' => fn () => $moodle->deleteCohorts(),
            'moodle:courses' => fn () => $moodle->deleteCourses(),
            'moodle:grade_items' => null, // no separate call - reported from the courses step
            'moodle:categories' => fn () => $moodle->deleteCategories(),
            'moodle:users' => fn () => $moodle->deleteUsers(),
        ];

        foreach ($steps as $target => $call) {
            $step = $run->steps()->where('target', $target)->first();
            if ($step === null) {
                continue;
            }

            if (! $info['reachable']) {
                $step->update(['status' => 'skipped', 'error' => 'Moodle unreachable.', 'finished_at' => now()]);
                $anyIssue = true;

                continue;
            }

            $fn = InstanceResetMoodleService::requiredFunctions()[$target];
            if (! in_array($fn, $info['enabledFunctions'], true)) {
                $step->update(['status' => 'skipped', 'error' => "The token cannot call {$fn}.", 'finished_at' => now()]);
                $anyIssue = true;

                continue;
            }

            if ($call === null) {
                $step->update(['status' => 'done', 'started_at' => now(), 'finished_at' => now(), 'error' => 'Deleted with their course.']);

                continue;
            }

            $step->update(['status' => 'running', 'started_at' => now()]);
            $result = $call();
            $status = $result['error'] !== null && $result['deleted'] === 0 && $result['total'] > 0 ? 'failed' : 'done';
            if ($status === 'failed') {
                $anyIssue = true;
            }
            if (($result['keptIds'] ?? []) !== [] || $result['error'] !== null) {
                $anyIssue = $anyIssue || ($result['total'] > $result['deleted']);
            }

            $step->update([
                'status' => $status, 'total' => $result['total'], 'deleted' => $result['deleted'],
                'error' => $result['error'], 'detail' => ['keptIds' => $result['keptIds'] ?? []], 'finished_at' => now(),
            ]);
            $run->increment('deleted_rows', 0); // Moodle entities aren't portal rows - not counted toward deletedRows
        }

        return $anyIssue;
    }

    private function runFixups(InstanceResetRun $run, array $tables, array $resolvedGroups): void
    {
        $tableSet = array_fill_keys($tables, true);

        // NULL fix-ups: a setNull reference whose parent is being cleared
        // but whose child's table is NOT in the closure (it survives).
        foreach (ResetCatalogue::allTables() as $parent) {
            if (! isset($tableSet[$parent])) {
                continue;
            }
            foreach (ReferenceGraph::nullFixupsFor($parent) as [$childTable, $col]) {
                if (isset($tableSet[$childTable])) {
                    continue; // child is itself being deleted - nothing to null
                }
                if (! \Illuminate\Support\Facades\Schema::hasTable($childTable) || ! \Illuminate\Support\Facades\Schema::hasColumn($childTable, $col)) {
                    continue;
                }
                DB::table($childTable)->whereIn($col, fn ($q) => $q->select('id')->from($parent))->update([$col => null]);
            }
        }

        // Actor fix-ups: a reference to `users` on a surviving row
        // (survivor rows of CLEAR_PARTIAL tables, or any other table not
        // in the closure) pointing at a user about to be deleted.
        $usersBeingDeleted = isset($tableSet['users']); // whole users table in closure handled by delete phase itself
        if (! $usersBeingDeleted) {
            return;
        }
        $resolver = app(ClosureResolver::class);
        $deletedUserIds = $resolver->usersToDelete($resolvedGroups);
        if ($deletedUserIds === []) {
            return;
        }

        foreach (ReferenceGraph::userReferences() as [$table, $col, $onDelete]) {
            if (isset($tableSet[$table])) {
                continue; // this table's rows are themselves being deleted
            }
            if (! \Illuminate\Support\Facades\Schema::hasTable($table) || ! \Illuminate\Support\Facades\Schema::hasColumn($table, $col)) {
                continue;
            }
            if ($onDelete === 'restrict') {
                // A required actor column on a surviving row - re-point to the acting admin rather than leave it dangling.
                DB::table($table)->whereIn($col, $deletedUserIds)->update([$col => $run->started_by_user_id]);
            } else {
                DB::table($table)->whereIn($col, $deletedUserIds)->update([$col => null]);
            }
        }
    }

    /** @return bool true if a table failed and the run should stop */
    private function runDeletePhase(InstanceResetRun $run, ClosureResolver $resolver, array $tables, array $resolvedGroups): bool
    {
        // Decided once, before anything goes (2026-11-24): the account tables
        // (user_roles, tokens) are emptied before `users`, so asking again per
        // table found no applicant/student role left and kept those logins.
        $userIds = $resolver->usersToDelete($resolvedGroups);

        foreach ($tables as $t) {
            $step = $run->steps()->where('target', "table:{$t}")->where('phase', 'delete')->first();
            if ($step === null) {
                continue;
            }

            $step->update(['status' => 'running', 'started_at' => now()]);

            try {
                $deleted = match (true) {
                    $t === 'users' => $this->deleteUsers($userIds),
                    // Only the rows of accounts being deleted: the super admins'
                    // role grants and tokens stay (these were emptied completely
                    // before 2026-11-19, leaving the survivors with no role).
                    in_array($t, ResetCatalogue::RESET_PARTIAL_TABLES, true) => $this->deleteUserRows($t, $userIds),
                    default => $this->deleteTable($t),
                };

                $step->update(['status' => 'done', 'total' => $deleted, 'deleted' => $deleted, 'finished_at' => now()]);
                $run->increment('deleted_rows', $deleted);
            } catch (Throwable $e) {
                Log::error('Instance reset: table delete failed', ['runId' => $run->id, 'table' => $t, 'error' => $e->getMessage()]);
                $step->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
                $run->steps()->where('phase', '!=', 'moodle')->where('seq', '>', $step->seq)->update(['status' => 'skipped', 'error' => 'A prior table step failed.']);

                return true;
            }
        }

        return false;
    }

    private function deleteTable(string $table): int
    {
        // Last line of defence: only an explicitly listed RESET table is ever emptied.
        if (ResetCatalogue::isProtected($table) || ! in_array($table, ResetCatalogue::RESET_TABLES, true)) {
            throw new \LogicException("Instance reset refused to empty '{$table}': it is not in ResetCatalogue::RESET_TABLES.");
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            $this->skipped[] = $table;

            return 0;
        }

        // Self-reference: NULL the column first so a batch delete never
        // violates the table's own FK against itself.
        foreach (ReferenceGraph::edges() as [$child, $col, $parent]) {
            if ($child === $table && $parent === $table) {
                DB::table($table)->update([$col => null]);
            }
        }

        // TRUNCATE when no surviving row anywhere else points at the table
        // (the reset empties those first, children before parents);
        // otherwise rows are deleted one batch at a time with FK checks on,
        // so nothing is left dangling.
        //
        // TRUNCATE commits on its own and cannot be rolled back, so there
        // is no transaction around it (the pre-run backup is the way back),
        // and it resets AUTO_INCREMENT: ids start again at 1, as on a fresh
        // install. TRUNCATE also never fires ON DELETE CASCADE / SET NULL,
        // which is fine here: every child of a truncated table is already
        // empty. FOREIGN_KEY_CHECKS is a session setting, so it is switched
        // off and back on through the same connection object that runs the
        // TRUNCATE, and switched back on even if the TRUNCATE fails.
        if ($this->canTruncate($table)) {
            $db = DB::connection();
            $total = $db->table($table)->count();
            $db->statement('SET FOREIGN_KEY_CHECKS=0');
            try {
                $db->statement('TRUNCATE TABLE `' . str_replace('`', '', $table) . '`');
            } finally {
                $db->statement('SET FOREIGN_KEY_CHECKS=1');
            }
            $this->truncated[] = $table;

            return $total;
        }

        $total = 0;
        do {
            $ids = DB::table($table)->orderBy('id')->limit(1000)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            DB::table($table)->whereIn('id', $ids)->delete();
            $total += $ids->count();
        } while (true);
        $this->rowDeleted[] = $table;

        return $total;
    }

    /** No surviving row in another table refers to $table (MySQL only; TRUNCATE commits on its own). */
    private function canTruncate(string $table): bool
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || DB::transactionLevel() > 0) {
            return false;
        }
        foreach (ReferenceGraph::edges() as $edge) {
            [$child, $col, $parent] = $edge;
            if ($parent !== $table || $child === $table) {
                continue;
            }
            if (\Illuminate\Support\Facades\Schema::hasTable($child) && \Illuminate\Support\Facades\Schema::hasColumn($child, $col)
                && DB::table($child)->whereNotNull($col)->exists()) {
                return false;
            }
        }

        return true;
    }

    /** @param list<int> $userIds */
    private function deleteUsers(array $userIds): int
    {
        $this->rowDeleted[] = 'users';
        if ($userIds === []) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($userIds, 1000) as $chunk) {
            DB::table('users')->whereIn('id', $chunk)->delete();
            $total += count($chunk);
        }

        return $total;
    }

    /**
     * A RESET_PARTIAL_TABLES table: only the rows of the accounts being
     * deleted, never truncated, so the surviving super admins keep theirs.
     *
     * @param list<int> $userIds
     */
    private function deleteUserRows(string $table, array $userIds): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            $this->skipped[] = $table;

            return 0;
        }
        $this->rowDeleted[] = $table;
        if ($userIds === []) {
            return 0;
        }

        $total = 0;
        foreach (array_chunk($userIds, 1000) as $chunk) {
            $q = DB::table($table);
            $q = $table === 'personal_access_tokens'
                ? $q->where('tokenable_type', User::class)->whereIn('tokenable_id', $chunk)
                : $q->whereIn('user_id', $chunk);
            $total += $q->delete();
        }

        return $total;
    }

    /** @return array<string, array{count: int, maxId: int|null}> row count and MAX(id) of every protected table that exists */
    private function protectedSnapshot(): array
    {
        $out = [];
        foreach (array_keys(ResetCatalogue::RESET_PROTECTED_TABLES) as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                continue;
            }
            $hasId = \Illuminate\Support\Facades\Schema::hasColumn($table, 'id');
            $out[$table] = [
                'count' => (int) DB::table($table)->count(),
                'maxId' => $hasId ? (DB::table($table)->max('id') === null ? null : (int) DB::table($table)->max('id')) : null,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, array{count: int, maxId: int|null}> $before
     * @param array<string, array{count: int, maxId: int|null}> $after
     * @return list<string> one line per protected table that changed
     */
    private function protectedChanges(array $before, array $after): array
    {
        $changed = [];
        foreach ($before as $table => $b) {
            $a = $after[$table] ?? ['count' => 0, 'maxId' => null];
            if ($a !== $b) {
                $changed[] = "{$table} (rows {$b['count']} -> {$a['count']}, max id " . ($b['maxId'] ?? 'none') . ' -> ' . ($a['maxId'] ?? 'none') . ')';
            }
        }

        return $changed;
    }

    /** @param list<string> $tables the run's closure */
    private function logSummary(InstanceResetRun $run, array $tables, array $changed): void
    {
        Log::info('Instance reset: delete phase summary', [
            'runId' => $run->id,
            'truncated' => $this->truncated,
            'deletedRowByRow' => $this->rowDeleted,
            'skippedMissingTable' => $this->skipped,
            'notInSelectedGroups' => array_values(array_diff(array_merge(ResetCatalogue::RESET_TABLES, ResetCatalogue::RESET_PARTIAL_TABLES), $tables)),
            'protectedUntouched' => array_keys(ResetCatalogue::RESET_PROTECTED_TABLES),
            'protectedChanged' => $changed,
        ]);
    }
}
