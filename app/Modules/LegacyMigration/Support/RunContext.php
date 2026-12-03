<?php

namespace App\Modules\LegacyMigration\Support;

use App\Models\LegacyMigration\LegacyMigrationRun;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Everything one step run needs: where to write, how to report, and the
 * dry-run switch.
 *
 * Dry run = nothing is written to the new app's tables. Every write goes
 * through insert()/update()/mapPut(); in a dry run they only count and
 * hand back placeholder ids (negative numbers), and the id map is kept in
 * memory. Bookkeeping (the run row, issues, the console log) is always
 * written, so the super admin sees exactly what a live run would do.
 *
 * Live run = each legacy record is written inside its own transaction
 * (atomic()), so one bad record never leaves a half-created person behind,
 * and every step can simply be run again: records already in
 * legacy_id_map are skipped.
 */
class RunContext
{
    /** @var array<string, array{created:int, updated:int, skipped:int, failed:int}> */
    private array $counts = [];

    /** @var array{error:int, warning:int, info:int} */
    private array $issueCounts = ['error' => 0, 'warning' => 0, 'info' => 0];

    /** Issues raised inside atomic() wait here so a rollback cannot lose them. */
    private array $pendingIssues = [];

    /** @var array<string, int> dry-run id map: "table|id|entity" => placeholder id */
    private array $memoryMap = [];

    /** @var array<string, int> issues recorded per code, for the per-code cap */
    private array $issuesPerCode = [];

    private int $fakeId = 0;

    private float $lastFlush = 0.0;

    /** @var resource|null */
    private $log = null;

    /** @var callable(string):void|null */
    private $echo;

    public readonly ConnectionInterface $legacy;

    public function __construct(
        public readonly LegacyMigrationRun $run,
        ?callable $echo = null,
    ) {
        $this->legacy = DB::connection(config('legacy_migration.connection', 'legacy'));
        $this->echo = $echo;
        if (! $run->dry_run && $run->exists && ! $run->records_tracked) {
            $run->forceFill(['records_tracked' => true])->save();
        }

        $path = $run->logPath();
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        $this->log = @fopen($path, 'a') ?: null;
    }

    public function __destruct()
    {
        if (is_resource($this->log)) {
            fclose($this->log);
        }
    }

    public function isDryRun(): bool
    {
        return (bool) $this->run->dry_run;
    }

    /** The step being run now (a selected-people run runs several in turn). */
    private ?string $step = null;

    public function step(): string
    {
        return $this->step ?? $this->run->step;
    }

    public function setStep(string $step): void
    {
        if ($step !== $this->step()) {
            $this->handled = null;   // handled issues are per step
        }
        $this->step = $step;
    }

    /** Lower-cased emails this run is limited to, or null for every record. */
    public function selectedEmails(): ?array
    {
        return $this->run->selectedEmails();
    }

    /** @var array<string, true>|null */
    private ?array $refresh = null;

    /** Should this already-migrated person's status be updated from the old portal? */
    public function refreshes(?string $email): bool
    {
        $this->refresh ??= array_fill_keys($this->run->refreshEmails(), true);

        return $email !== null && isset($this->refresh[LegacyValues::email($email) ?? '']);
    }

    public function limit(): ?int
    {
        return $this->run->row_limit !== null ? (int) $this->run->row_limit : null;
    }

    // ------------------------------------------------------------------ output

    public function line(string $message): void
    {
        $line = '['.now()->format('H:i:s').'] '.$message;
        if (is_resource($this->log)) {
            fwrite($this->log, $line.PHP_EOL);
            fflush($this->log);
        }
        if ($this->echo !== null) {
            ($this->echo)($line);
        }
    }

    // ---------------------------------------------------------------- counters

    public function count(string $entity, string $what, int $by = 1): void
    {
        if ($what === 'failed') {
            $this->failed($entity, $by);

            return;
        }
        $this->counts[$entity] ??= ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $this->counts[$entity][$what] = ($this->counts[$entity][$what] ?? 0) + $by;
    }

    /** @var array<string, array{code: string, handled: bool}> entity => the issue just raised for it */
    private array $lastProblem = [];

    /**
     * A failed record, tallied by the code of the issue raised for it just
     * before (counts[entity]['failReasons'][code] => n), so the run says why
     * every failure happened (2026-11-13: "5 failed" showed with no reason).
     * If that issue was marked handled in an earlier run, the record is not
     * a failure any more: it is counted as skipped, with that reason.
     */
    private function failed(string $entity, int $by): void
    {
        $problem = $this->lastProblem[$entity] ?? null;
        unset($this->lastProblem[$entity]);
        if ($problem !== null && $problem['handled']) {
            $this->skip($entity, "Left out: its {$problem['code']} issue was marked handled in an earlier run.", $by);

            return;
        }

        $this->counts[$entity] ??= ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $this->counts[$entity]['failed'] += $by;
        $code = $problem['code'] ?? 'UNKNOWN';
        $this->counts[$entity]['failReasons'] ??= [];
        $this->counts[$entity]['failReasons'][$code] = ($this->counts[$entity]['failReasons'][$code] ?? 0) + $by;
    }

    /**
     * Count one record that was left alone, with the reason why. Reasons are
     * tallied per entity (counts[entity]['skipReasons'][reason] => n) so the
     * run summary, CLI and Records table can say why every skip happened.
     */
    public function skip(string $entity, string $reason, int $by = 1): void
    {
        $this->count($entity, 'skipped', $by);
        $this->counts[$entity]['skipReasons'] ??= [];
        $this->counts[$entity]['skipReasons'][$reason] = ($this->counts[$entity]['skipReasons'][$reason] ?? 0) + $by;
    }

    /** @var array{0: ?string, 1: string}|null */
    private ?array $currentSession = null;

    /** The old portal's current session, e.g. "2026/2027" (see LegacyCurrentSession). */
    public function currentSession(): ?string
    {
        return $this->currentSessionInfo()[0];
    }

    /** @return array{0: ?string, 1: string} [session, where it came from] */
    public function currentSessionInfo(): array
    {
        if ($this->currentSession === null) {
            $this->currentSession = LegacyCurrentSession::resolve($this->legacy, config('legacy_migration.current_session'));
            $setting = config('legacy_migration.current_session');
            $this->line('Current session: '.($this->currentSession[0] ?? 'unknown').' ('.$this->currentSession[1].').');
            $this->line('LEGACY_CURRENT_SESSION on this server: '.(is_string($setting) && trim($setting) !== '' ? '"'.$setting.'"' : 'not set').'.');
        }

        return $this->currentSession;
    }

    public function counts(): array
    {
        return $this->counts;
    }

    public function issueCounts(): array
    {
        return $this->issueCounts;
    }

    // ------------------------------------------------------------------ issues

    /**
     * Record a problem with one legacy record. At most 2000 rows are stored
     * per code per run (the rest are only counted), so a systemic problem
     * cannot flood the table; the summary line says how many were dropped.
     */
    public function issue(string $severity, string $code, string $entity, ?string $legacyTable, string|int|null $legacyId, string $message, array $context = []): void
    {
        // Marked handled in an earlier run of this step (same code, same old
        // record): not stored or counted again (2026-11-13). Issues about the
        // whole step (no record) always come back: their cause can return.
        $handled = $legacyId !== null && $this->wasHandled($code, $legacyTable, (string) $legacyId);
        if ($severity !== 'info') {
            $this->lastProblem[$entity] = ['code' => $code, 'handled' => $handled];
        }
        if ($handled) {
            $this->handledRepeats[$code] = ($this->handledRepeats[$code] ?? 0) + 1;

            return;
        }

        $this->issueCounts[$severity]++;
        $this->issuesPerCode[$code] = ($this->issuesPerCode[$code] ?? 0) + 1;
        if ($this->issuesPerCode[$code] > 2000) {
            return;
        }

        $this->pendingIssues[] = [
            'run_id' => $this->run->id,
            'step' => $this->step(),
            'entity' => $entity,
            'legacy_table' => $legacyTable,
            'legacy_id' => $legacyId !== null ? (string) $legacyId : null,
            'severity' => $severity,
            'code' => $code,
            'message' => mb_substr($message, 0, 1000),
            'context' => $context === [] ? null : json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => now(),
        ];

        if (count($this->pendingIssues) >= 200 && DB::transactionLevel() === 0) {
            $this->flushIssues();
        }
    }

    public function error(string $code, string $entity, ?string $table, string|int|null $id, string $message, array $context = []): void
    {
        $this->issue('error', $code, $entity, $table, $id, $message, $context);
    }

    public function warning(string $code, string $entity, ?string $table, string|int|null $id, string $message, array $context = []): void
    {
        $this->issue('warning', $code, $entity, $table, $id, $message, $context);
    }

    public function info(string $code, string $entity, ?string $table, string|int|null $id, string $message, array $context = []): void
    {
        $this->issue('info', $code, $entity, $table, $id, $message, $context);
    }

    public function flushIssues(): void
    {
        if ($this->pendingIssues === []) {
            return;
        }
        foreach (array_chunk($this->pendingIssues, 200) as $chunk) {
            DB::table('legacy_migration_issues')->insert($chunk);
        }
        $this->pendingIssues = [];
    }

    /** @var array<string, true>|null "code|table|id" handled in earlier runs of this step */
    private ?array $handled = null;

    /** @var array<string, int> code => issues skipped because they were handled before */
    private array $handledRepeats = [];

    private function wasHandled(string $code, ?string $table, string $legacyId): bool
    {
        if ($this->handled === null) {
            $this->handled = [];
            DB::table('legacy_migration_issues')
                ->where('step', $this->step())
                ->whereNotNull('resolved_at')
                ->whereNotNull('legacy_id')
                ->select('code', 'legacy_table', 'legacy_id')
                ->distinct()
                ->orderBy('code')
                ->each(function ($r) {
                    $this->handled[$r->code.'|'.$r->legacy_table.'|'.$r->legacy_id] = true;
                }, 2000);
        }

        return isset($this->handled[$code.'|'.$table.'|'.$legacyId]);
    }

    /** One summary line per code whose issues went over the storage cap, and per code skipped as handled. */
    public function reportDroppedIssues(): void
    {
        foreach ($this->handledRepeats as $code => $n) {
            $this->line("Note: {$n} {$code} issue(s) were marked handled in an earlier run; not shown again.");
        }
        foreach ($this->issuesPerCode as $code => $n) {
            if ($n > 2000) {
                $this->line("Note: {$n} issues with code {$code}; only the first 2000 were stored.");
            }
        }
    }

    // ------------------------------------------------------------------ writes

    /** Run $fn for one legacy record: in a transaction when live; failures become `error` issues. */
    public function atomic(string $entity, string $legacyTable, string|int $legacyId, callable $fn): bool
    {
        $this->lastProblem = [];
        try {
            if ($this->isDryRun()) {
                $fn();
            } else {
                DB::transaction(fn () => $fn());
            }
            $this->flushIssuesIfIdle();

            return true;
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->error('RECORD_FAILED', $entity, $legacyTable, $legacyId, 'Could not migrate this record: '.$e->getMessage(), ['exception' => class_basename($e)]);
            $this->count($entity, 'failed');
            $this->flushIssuesIfIdle();

            return false;
        }
    }

    public function insert(string $table, array $row): int
    {
        if ($this->isDryRun()) {
            return --$this->fakeId;
        }

        $id = (int) DB::table($table)->insertGetId($row);
        // Recorded in the same transaction, so a rolled-back record leaves no
        // trace; a revert deletes exactly these rows (see LegacyRunReverter).
        if ($id > 0) {
            DB::table('legacy_run_records')->insert(['run_id' => $this->run->id, 'new_table' => $table, 'new_id' => $id, 'created_at' => now()]);
        }

        return $id;
    }

    public function update(string $table, int $id, array $values): void
    {
        if ($this->isDryRun() || $id < 0 || $values === []) {
            return;
        }
        DB::table($table)->where('id', $id)->update($values);
    }

    /** Insert unless a row matching $match exists; returns [id, created]. */
    public function firstOrInsert(string $table, array $match, array $values = []): array
    {
        $id = DB::table($table)->where($match)->value('id');
        if ($id !== null) {
            return [(int) $id, false];
        }

        return [$this->insert($table, array_merge($match, $values)), true];
    }

    // ------------------------------------------------------------------ id map

    /** @var array<string, true> "table:id" rows already confirmed to exist this run */
    private array $mapVerified = [];

    /** @var array<string, int> entity => stale map rows dropped this run */
    private array $staleMap = [];

    /**
     * The new id a legacy record was migrated to, or null if it was not.
     *
     * A map row whose new record no longer exists (deleted by Instance Reset,
     * which empties academic tables but not legacy_id_map, or by hand) is
     * stale: it is dropped and treated as "not migrated", so the step creates
     * the record again instead of pointing new rows at a missing id. Found
     * live 2026-11-12: Courses failed with a foreign-key error on
     * owning_department_id = 2 because the map still named a deleted
     * department.
     */
    public function mapGet(string $legacyTable, string|int $legacyId, string $entity): ?int
    {
        $key = $legacyTable.'|'.$legacyId.'|'.$entity;
        if (array_key_exists($key, $this->memoryMap)) {
            return $this->memoryMap[$key];
        }

        $row = DB::table('legacy_id_map')
            ->where('legacy_table', $legacyTable)
            ->where('legacy_id', (string) $legacyId)
            ->where('entity', $entity)
            ->first(['id', 'new_table', 'new_id']);
        if ($row === null) {
            return null;
        }

        $newId = (int) $row->new_id;
        $check = $row->new_table.':'.$newId;
        if ($newId <= 0 || isset($this->mapVerified[$check])) {
            return $newId;
        }
        if (DB::table($row->new_table)->where('id', $newId)->exists()) {
            $this->mapVerified[$check] = true;

            return $newId;
        }

        if ($this->isDryRun()) {
            $this->memoryMap[$key] = null;   // a dry run never writes; remember it is gone
        } else {
            DB::table('legacy_id_map')->where('id', $row->id)->delete();
        }
        if (($this->staleMap[$entity] = ($this->staleMap[$entity] ?? 0) + 1) === 1) {
            $this->info('STALE_ID_MAP', $entity, $legacyTable, $legacyId, "An earlier run migrated this $entity to {$row->new_table} #$newId, which no longer exists (deleted by Instance Reset or by hand). It is migrated again; further ones are not listed.");
        }

        return null;
    }

    public function mapPut(string $legacyTable, string|int $legacyId, string $entity, string $newTable, int $newId): void
    {
        if ($this->isDryRun()) {
            $this->memoryMap[$legacyTable.'|'.$legacyId.'|'.$entity] = $newId;

            return;
        }

        unset($this->memoryMap[$legacyTable.'|'.$legacyId.'|'.$entity]);
        DB::table('legacy_id_map')->updateOrInsert(
            ['legacy_table' => $legacyTable, 'legacy_id' => (string) $legacyId, 'entity' => $entity],
            ['new_table' => $newTable, 'new_id' => $newId, 'run_id' => $this->run->id, 'created_at' => now()],
        );
    }

    // -------------------------------------------------------- progress/cancel

    public function setTotal(int $total, ?string $label = null): void
    {
        $this->run->forceFill(['progress_total' => $total, 'progress_current' => 0, 'progress_label' => $label])->save();
        $this->lastFlush = microtime(true);
    }

    /**
     * Advance progress. Every ~2 s the run row is updated (heartbeat,
     * counters) and a cancel request is honoured - between records, never
     * in the middle of one.
     */
    public function tick(int $by = 1): void
    {
        $this->run->progress_current += $by;
        if (microtime(true) - $this->lastFlush < 2.0) {
            return;
        }
        $this->checkpoint();
    }

    public function checkpoint(): void
    {
        $this->lastFlush = microtime(true);
        $this->flushIssuesIfIdle();

        $cancel = (bool) DB::table('legacy_migration_runs')->where('id', $this->run->id)->value('cancel_requested');
        $this->run->forceFill([
            'heartbeat_at' => now(),
            'counts' => $this->counts,
            'issue_counts' => $this->issueCounts,
        ])->save();

        if ($cancel) {
            throw new CancelledException('Cancelled by a super admin.');
        }
    }

    private function flushIssuesIfIdle(): void
    {
        if (DB::transactionLevel() === 0) {
            $this->flushIssues();
        }
    }
}
