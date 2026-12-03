<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\LegacyMigration\LegacyMigrationIssue;
use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Services\GatewayAssignmentService;
use App\Modules\LegacyMigration\Exceptions\LegacyMigrationException;
use App\Modules\LegacyMigration\Steps\StepCatalogue;
use App\Modules\LegacyMigration\Support\IssueFix;
use App\Modules\LegacyMigration\Support\LegacyValues;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Everything the super admin screen shows or does (docs/legacy-migration/API_CONTRACT.md). */
class LegacyMigrationService
{
    public function __construct(private readonly RunLauncher $launcher)
    {
    }

    // ---------------------------------------------------------------- runs

    /** The queued/running run, after marking a dead one (process gone or heartbeat stale) as failed. */
    public function activeRun(): ?LegacyMigrationRun
    {
        $run = LegacyMigrationRun::query()->whereIn('status', [LegacyMigrationRun::QUEUED, LegacyMigrationRun::RUNNING])->latest('id')->first();
        if ($run === null) {
            return null;
        }
        $stale = (int) config('legacy_migration.stale_after_seconds', 300);
        $last = $run->heartbeat_at ?? $run->started_at ?? $run->created_at;
        $processGone = $run->status === LegacyMigrationRun::RUNNING && $run->pid && function_exists('posix_kill') && ! @posix_kill((int) $run->pid, 0);
        if ($processGone || ($last !== null && $last->diffInSeconds(now()) > $stale)) {
            $run->forceFill([
                'status' => LegacyMigrationRun::FAILED,
                'error' => $processGone ? 'The server process stopped unexpectedly. Check storage/logs and run the step again (it skips what is already done).' : "The run sent no heartbeat for over {$stale} seconds and was marked failed. Run the step again (it skips what is already done).",
                'finished_at' => now(),
                'pid' => null,
            ])->save();

            return null;
        }

        return $run;
    }

    /**
     * Why $step cannot start now, or null. Earlier write steps must have a
     * successful LIVE run (for dry runs too: a dry run needs the real rows
     * of earlier steps). A live run of a write step also needs preflight to
     * have run once. Its open errors do NOT block (decided 2026-11-11): they
     * are listed at the top of the run's console instead (openPreflightErrors)
     * and the affected records surface again as issues of the step itself.
     */
    public function blockedReason(string $step, bool $dryRun): ?string
    {
        foreach (StepCatalogue::dependsOn($step) as $dep) {
            if ($this->lastSucceeded($dep, false) === null) {
                return 'Run "' . StepCatalogue::get($dep)->title() . '" for real first.';
            }
        }
        if (! $dryRun && ! StepCatalogue::get($step)->readOnly()) {
            return $this->preflightGate();
        }

        return null;
    }

    private function preflightGate(): ?string
    {
        $preflight = $this->lastSucceeded('preflight', null);
        if ($preflight === null) {
            return 'Run "Check both systems" (preflight) first.';
        }

        return null;
    }

    /** code => count of the latest successful preflight's unresolved errors. */
    public function openPreflightErrors(): array
    {
        $preflight = $this->lastSucceeded('preflight', null);
        if ($preflight === null) {
            return [];
        }

        return LegacyMigrationIssue::query()->where('run_id', $preflight->id)->where('severity', 'error')->whereNull('resolved_at')
            ->selectRaw('code, COUNT(*) as n')->groupBy('code')->pluck('n', 'code')->map(fn ($n) => (int) $n)->all();
    }

    public function start(User $actor, string $step, bool $dryRun, ?int $limit, ?string $confirmation): LegacyMigrationRun
    {
        $definition = StepCatalogue::get($step);
        if ($definition->readOnly()) {
            $dryRun = false;
        }
        if (($active = $this->activeRun()) !== null) {
            throw new LegacyMigrationException('RUN_IN_PROGRESS', "Run #{$active->id} ({$active->step}) is still in progress.", ['runId' => $active->id], 409);
        }
        if (($reason = $this->blockedReason($step, $dryRun)) !== null) {
            throw new LegacyMigrationException('STEP_BLOCKED', $reason, ['blockedReason' => $reason]);
        }
        if (! $dryRun && ! $definition->readOnly() && $confirmation !== $step) {
            throw new LegacyMigrationException('CONFIRMATION_REQUIRED', "Type \"$step\" to confirm a live run.", ['errors' => ['confirmation' => ["Type \"$step\" to confirm."]]]);
        }

        $run = LegacyMigrationRun::query()->create([
            'step' => $step,
            'dry_run' => $dryRun,
            'row_limit' => $dryRun ? $limit : null,
            'status' => LegacyMigrationRun::QUEUED,
            'started_by' => $actor->id,
            'heartbeat_at' => now(),
        ]);
        app(AuditService::class)->log([
            'userId' => $actor->id,
            'action' => 'SYNC',
            'entityType' => 'LegacyMigrationRun',
            'entityId' => $run->id,
            'newValues' => ['step' => $run->step, 'dryRun' => (bool) $run->dry_run, 'limit' => $run->row_limit],
        ]);
        $this->launcher->launch($run);

        return $run->fresh();
    }

    /** The people steps a selected-people run goes through, in catalogue order. */
    public const SELECTED_STEPS = ['students', 'applicants', 'payments'];

    /**
     * Migrate only these people (2026-11-13: from the LMS pull's skipped list
     * or an uploaded action sheet): Students, Applicants and, once Payments
     * has had a full live run, Payments - each limited to rows with these
     * emails. Records already migrated are skipped as usual.
     *
     * $refresh: emails whose already-migrated records are brought up to
     * date from the old portal (VALID action). $links: email => LMS user
     * {id, username, role}, linked once the run has created the account.
     *
     * @param  list<string>  $emails
     * @param  list<string>  $refresh
     * @param  array<string, array{id: int, username: string, role: string}>  $links
     */
    public function startSelected(User $actor, array $emails, bool $dryRun, ?string $label = null, array $refresh = [], array $links = []): LegacyMigrationRun
    {
        $emails = array_values(array_unique(array_filter(array_map(fn ($e) => LegacyValues::email((string) $e), $emails))));
        if ($emails === []) {
            throw new LegacyMigrationException('NO_EMAILS', 'None of the selected people has a valid email to look up in the old portal.');
        }
        if (($active = $this->activeRun()) !== null) {
            throw new LegacyMigrationException('RUN_IN_PROGRESS', "Run #{$active->id} ({$active->step}) is still in progress. Wait for it to finish, then try again.", ['runId' => $active->id], 409);
        }
        $steps = [];
        foreach (self::SELECTED_STEPS as $step) {
            if ($step === 'payments' && $this->lastSucceeded('payments', false) === null) {
                continue;   // never set up (fee types); a full Payments run comes first
            }
            if (($reason = $this->blockedReason($step, $dryRun)) !== null) {
                throw new LegacyMigrationException('STEP_BLOCKED', StepCatalogue::get($step)->title() . ': ' . $reason, ['blockedReason' => $reason]);
            }
            $steps[] = $step;
        }

        $run = LegacyMigrationRun::query()->create([
            'step' => $steps[0],
            'dry_run' => $dryRun,
            'row_limit' => null,
            'status' => LegacyMigrationRun::QUEUED,
            'started_by' => $actor->id,
            'heartbeat_at' => now(),
            'scope' => [
                'emails' => $emails,
                'steps' => $steps,
                'label' => $label !== null ? mb_substr($label, 0, 120) : null,
                'refresh' => array_values(array_intersect($emails, array_map(fn ($e) => LegacyValues::email($e) ?? '', $refresh))),
                'links' => $links,
            ],
        ]);
        app(AuditService::class)->log([
            'userId' => $actor->id,
            'action' => 'SYNC',
            'entityType' => 'LegacyMigrationRun',
            'entityId' => $run->id,
            'newValues' => ['steps' => $steps, 'dryRun' => $dryRun, 'people' => count($emails), 'label' => $label],
        ]);
        $this->launcher->launch($run);

        return $run->fresh();
    }

    public function cancel(int $id): LegacyMigrationRun
    {
        $run = LegacyMigrationRun::query()->findOrFail($id);
        if (! $run->isActive()) {
            throw new LegacyMigrationException('NOT_ACTIVE', 'This run has already finished.', [], 409);
        }
        $run->forceFill(['cancel_requested' => true])->save();
        if ($run->status === LegacyMigrationRun::QUEUED && $run->started_at === null) {
            $run->forceFill(['status' => LegacyMigrationRun::CANCELLED, 'finished_at' => now(), 'error' => 'Cancelled before it started.'])->save();
        }

        return $run->fresh();
    }

    public function listRuns(int $page, ?string $step): array
    {
        $this->activeRun();
        $paginator = LegacyMigrationRun::query()->with('startedBy', 'revertedBy')
            ->when($step, fn ($q) => $q->where('step', $step))
            ->orderByDesc('id')->paginate(20, ['*'], 'page', $page);

        return ['data' => $paginator->getCollection()->map(fn ($r) => $this->runSummary($r))->all(), 'meta' => $this->meta($paginator)];
    }

    public function showRun(int $id, int $afterLine): array
    {
        $this->activeRun();
        $run = LegacyMigrationRun::query()->with('startedBy', 'revertedBy')->findOrFail($id);
        $lines = $this->logLines($run);

        return $this->runSummary($run, count($lines)) + ['output' => array_slice($lines, max(0, $afterLine))];
    }

    public function runSummary(LegacyMigrationRun $run, ?int $outputLines = null): array
    {
        return [
            'id' => $run->id,
            'step' => $run->step,
            'dryRun' => (bool) $run->dry_run,
            'status' => $run->status,
            'startedBy' => $run->startedBy ? ['id' => $run->startedBy->id, 'name' => trim($run->startedBy->first_name . ' ' . $run->startedBy->last_name), 'email' => $run->startedBy->email] : null,
            'createdAt' => optional($run->created_at)->toIso8601String(),
            'startedAt' => optional($run->started_at)->toIso8601String(),
            'finishedAt' => optional($run->finished_at)->toIso8601String(),
            'heartbeatAt' => optional($run->heartbeat_at)->toIso8601String(),
            'progress' => ['current' => (int) $run->progress_current, 'total' => (int) $run->progress_total, 'label' => $run->progress_label],
            'counts' => (object) ($run->counts ?? []),
            'issueCounts' => array_merge(['error' => 0, 'warning' => 0, 'info' => 0], $run->issue_counts ?? []),
            'error' => $run->error,
            'outputLines' => $outputLines ?? count($this->logLines($run)),
            'command' => RunLauncher::commandFor($run),
            // Limited to selected people (2026-11-13), else null.
            'scope' => $run->selectedEmails() === null ? null : [
                'emails' => $run->selectedEmails(),
                'steps' => $run->stepsToRun(),
                'label' => $run->scope['label'] ?? null,
            ],
            // Revert (2026-11-12): exact = the run recorded every row it created.
            'revert' => [
                'possible' => ! $run->dry_run && $run->reverted_at === null && ! $run->isActive(),
                'exact' => (bool) $run->records_tracked,
                'revertedAt' => optional($run->reverted_at)->toIso8601String(),
                'revertedBy' => $run->reverted_by !== null && ($u = $run->revertedBy) ? trim($u->first_name . ' ' . $u->last_name) : null,
                'summary' => $run->revert_summary,
            ],
        ];
    }

    private function logLines(LegacyMigrationRun $run): array
    {
        $path = $run->logPath();

        return is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    private function lastSucceeded(string $step, ?bool $dryRun): ?LegacyMigrationRun
    {
        // A reverted run no longer counts: what it created is gone.
        // A run limited to selected people is not a full run of the step.
        return LegacyMigrationRun::query()->where('step', $step)->where('status', LegacyMigrationRun::SUCCEEDED)
            ->whereNull('reverted_at')->whereNull('scope')
            ->when($dryRun !== null, fn ($q) => $q->where('dry_run', $dryRun))
            ->latest('id')->first();
    }

    // ------------------------------------------------------------ overview

    public function overview(): array
    {
        $legacy = $this->legacyConnection();
        $active = $this->activeRun();
        $steps = [];
        $totals = ['legacyRecords' => 0, 'migrated' => 0, 'openIssues' => ['error' => 0, 'warning' => 0, 'info' => 0]];

        foreach (StepCatalogue::all() as $key => $step) {
            $last = LegacyMigrationRun::query()->with('startedBy', 'revertedBy')->where('step', $key)->latest('id')->first();
            $live = $this->lastSucceeded($key, false);
            $dry = $this->lastSucceeded($key, true);
            $issues = $this->openIssueCounts($key);
            $legacyCount = $legacy['ok'] ? $step->legacyCount(DB::connection(config('legacy_migration.connection'))) : null;
            $migrated = $step->entities() === [] ? 0 : DB::table('legacy_id_map')->whereIn('entity', $step->entities())->count();

            $state = match (true) {
                $last !== null && $last->isActive() => 'running',
                $last !== null && $last->status === LegacyMigrationRun::FAILED => 'failed',
                $live !== null && $issues['error'] > 0 => 'needs_attention',
                $live !== null => 'done',
                $dry !== null => 'dry_run_ok',
                default => 'not_started',
            };

            $steps[] = [
                'key' => $key,
                'order' => StepCatalogue::order($key),
                'title' => $step->title(),
                'description' => $step->description(),
                'readOnly' => $step->readOnly(),
                'changesMoodle' => false,
                'dependsOn' => StepCatalogue::dependsOn($key),
                'state' => $state,
                // Only what blocks BOTH dry and live runs; a live-only block
                // (open preflight errors) comes back as 422 STEP_BLOCKED.
                'blockedReason' => $active !== null ? "Run #{$active->id} is in progress." : $this->blockedReason($key, true),
                'lastRun' => $last ? $this->runSummary($last) : null,
                'lastSucceededLiveAt' => optional($live?->finished_at)->toIso8601String(),
                'lastSucceededDryRunAt' => optional($dry?->finished_at)->toIso8601String(),
                'legacyCount' => $legacyCount,
                'migratedCount' => $migrated,
                'openIssues' => $issues,
            ];
            if (! $step->readOnly()) {
                $totals['legacyRecords'] += (int) $legacyCount;
                $totals['migrated'] += $migrated;
            }
            foreach ($issues as $severity => $n) {
                $totals['openIssues'][$severity] += $n;
            }
        }

        $gateway = null;
        try {
            $g = app(GatewayAssignmentService::class)->effectiveGateway(null);
            $gateway = $g ? ['provider' => Str::upper($g->provider), 'name' => $g->display_name, 'ready' => $g->health_status !== 'FAILED'] : null;
        } catch (Throwable) {
        }

        return [
            'legacyConnection' => $legacy,
            'activeRun' => $active ? $this->runSummary($active->load('startedBy')) : null,
            'steps' => $steps,
            'totals' => $totals,
            'safety' => [
                'moodleAutoSyncEnabled' => (bool) config('moodle.auto_sync_enabled'),
                'defaultGateway' => $gateway,
                // Kept for the frontend; any ready default gateway counts now (2026-11-18).
                'transactPayIsDefault' => $gateway !== null && $gateway['ready'],
                'credoArchived' => DB::table('legacy_credo_payments')->count(),
                'instanceResetLocked' => (bool) DB::table('instance_reset_state')->where('id', 1)->value('locked'),
            ],
        ];
    }

    /** Open issues of a step = unresolved issues of its LATEST run (a re-run supersedes older findings). */
    private function openIssueCounts(string $step): array
    {
        $runId = LegacyMigrationRun::query()->where('step', $step)->whereIn('status', [LegacyMigrationRun::SUCCEEDED, LegacyMigrationRun::FAILED])->max('id');
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
        if ($runId === null) {
            return $counts;
        }
        foreach (LegacyMigrationIssue::query()->where('run_id', $runId)->whereNull('resolved_at')
            ->select('severity', DB::raw('COUNT(*) as n'))->groupBy('severity')->get() as $row) {
            $counts[$row->severity] = (int) $row->n;
        }

        return $counts;
    }

    private function legacyConnection(): array
    {
        $name = config('legacy_migration.connection');
        $config = config("database.connections.$name", []);
        try {
            DB::connection($name)->getPdo();

            return ['ok' => true, 'host' => $config['host'] ?? null, 'database' => $config['database'] ?? null, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'host' => $config['host'] ?? null, 'database' => $config['database'] ?? null, 'error' => Str::limit($e->getMessage(), 300)];
        }
    }

    // -------------------------------------------------------------- issues

    /**
     * Without runId: only issues of each step's latest run (older runs'
     * findings are superseded); with runId: that run's issues.
     */
    public function issues(array $filters, int $page): array
    {
        $query = LegacyMigrationIssue::query()->with('resolvedBy');
        if (! empty($filters['runId'])) {
            $query->where('run_id', (int) $filters['runId']);
        } else {
            $latest = LegacyMigrationRun::query()->whereIn('status', [LegacyMigrationRun::SUCCEEDED, LegacyMigrationRun::FAILED])
                ->select(DB::raw('MAX(id)'))->groupBy('step');
            $query->whereIn('run_id', $latest);
        }
        $query->when($filters['step'] ?? null, fn ($q, $v) => $q->where('step', $v))
            ->when($filters['severity'] ?? null, fn ($q, $v) => $q->where('severity', $v))
            ->when(isset($filters['resolved']) && $filters['resolved'] !== '', fn ($q) => (bool) (int) $filters['resolved'] ? $q->whereNotNull('resolved_at') : $q->whereNull('resolved_at'))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('legacy_id', $v)->orWhere('code', $v)->orWhere('message', 'like', '%' . addcslashes($v, '%_') . '%')));

        $paginator = $query->orderByRaw("FIELD(severity, 'error', 'warning', 'info')")->orderBy('id')->paginate(50, ['*'], 'page', $page);

        return ['data' => $paginator->getCollection()->map(fn ($i) => $this->issue($i))->all(), 'meta' => $this->meta($paginator)];
    }

    public function resolveIssue(int $id, string $note, User $actor): array
    {
        $issue = LegacyMigrationIssue::query()->findOrFail($id);
        $issue->forceFill(['resolved_at' => now(), 'resolved_by' => $actor->id, 'resolution_note' => mb_substr($note, 0, 1000)])->save();

        return $this->issue($issue->load('resolvedBy'));
    }

    /** POST /issues/{id}/actions/{key}: a one-click fix (AccountActions). */
    public function runIssueAction(int $id, string $key, User $actor, \Illuminate\Http\Request $request): array
    {
        $issue = LegacyMigrationIssue::query()->findOrFail($id);
        $done = app(\App\Modules\LegacyMigration\Support\AccountActions::class)->run($issue, $key, $actor, $request);

        return ['message' => $done, 'issue' => $this->issue($issue->fresh()->load('resolvedBy'))];
    }

    public function issue(LegacyMigrationIssue $i): array
    {
        return [
            'id' => $i->id,
            'runId' => $i->run_id,
            'step' => $i->step,
            'entity' => $i->entity,
            'legacyTable' => $i->legacy_table,
            'legacyId' => $i->legacy_id,
            'severity' => $i->severity,
            'code' => $i->code,
            'message' => $i->message,
            'context' => (object) ($i->context ?? []),
            'fix' => $this->issueFix($i),
            'actions' => app(\App\Modules\LegacyMigration\Support\AccountActions::class)->for($i),
            'resolvedAt' => optional($i->resolved_at)->toIso8601String(),
            'resolvedBy' => $i->resolvedBy ? ['id' => $i->resolvedBy->id, 'name' => trim($i->resolvedBy->first_name . ' ' . $i->resolvedBy->last_name)] : null,
            'resolutionNote' => $i->resolution_note,
            'createdAt' => optional($i->created_at)->toIso8601String(),
        ];
    }

    /** @var array<string, ?string> "table:id" => whose old record it is */
    private array $legacyRowCache = [];

    /** Where and how to fix this issue (see IssueFix). Never throws. */
    private function issueFix(LegacyMigrationIssue $i): array
    {
        $table = $i->legacy_table;
        $id = $i->legacy_id;
        $record = null;
        // Only real old tables with a numeric id; program_key, session, etc. are the import's own keys.
        if ($table !== null && $id !== null && ctype_digit($id) && ! str_contains($table, '_key')) {
            $key = "$table:$id";
            if (! array_key_exists($key, $this->legacyRowCache)) {
                try {
                    $row = DB::connection(config('legacy_migration.connection', 'legacy'))->table($table)->where('id', (int) $id)->first();
                    $this->legacyRowCache[$key] = $row !== null ? IssueFix::describeRow((array) $row) : null;
                } catch (Throwable) {
                    $this->legacyRowCache[$key] = null;
                }
            }
            $record = $this->legacyRowCache[$key];
        }

        $matric = null;
        if ($i->code === 'LEVEL_DEFAULTED' && $table !== null && $id !== null) {
            $studentId = DB::table('legacy_id_map')->where('legacy_table', $table)->where('legacy_id', $id)->where('entity', 'student')->value('new_id');
            $matric = $studentId !== null ? DB::table('students')->where('id', $studentId)->value('matric_number') : null;
        }

        $connection = config('legacy_migration.connection', 'legacy');
        $database = config("database.connections.$connection.database");

        try {
            $stepTitle = StepCatalogue::get($i->step)->title();
        } catch (Throwable) {
            $stepTitle = $i->step;
        }

        return IssueFix::for($i->code, $stepTitle, $table, $id, (array) ($i->context ?? []), [
            'database' => is_string($database) && $database !== '' ? $database : null,
            'record' => $record,
            'studentMatric' => is_string($matric) ? $matric : null,
        ]);
    }

    // -------------------------------------------------------------- lookup

    public function lookup(string $q): array
    {
        $q = trim($q);
        $legacy = DB::connection(config('legacy_migration.connection'));
        $email = LegacyValues::email($q);
        $source = null;
        $row = null;

        foreach (['application_payments', 'users'] as $table) {
            $row = $legacy->table($table)->whereNull('deleted_at')
                ->where(fn ($w) => $w->whereRaw('UPPER(TRIM(reg_number)) = ?', [Str::upper($q)])
                    ->when($email !== null, fn ($x) => $x->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]))
                    ->orWhere('reference', $q))
                ->orderBy('id')->first();
            if ($row !== null) {
                $source = $table;
                break;
            }
        }
        if ($row === null && ($log = $legacy->table('payment_logs')->where('reference', $q)->first()) !== null) {
            $row = $legacy->table('application_payments')->where('id', $log->user_id)->first();
            $source = $row ? 'application_payments' : null;
        }

        $userId = $row ? DB::table('legacy_id_map')->where('legacy_table', $source)->where('legacy_id', (string) $row->id)->where('entity', 'user')->value('new_id') : null;
        if ($userId === null) {
            $userId = DB::table('users')->where(fn ($w) => $w->whereRaw('LOWER(username) = ?', [Str::lower($q)])->when($email, fn ($x) => $x->orWhereRaw('LOWER(email) = ?', [$email])))->value('id');
        }
        if ($row === null && $userId === null) {
            throw new LegacyMigrationException('NOT_FOUND', "Nobody matches \"$q\" in either system.", [], 404);
        }

        $payments = $row && $source === 'application_payments'
            ? $legacy->table('payment_logs')->where('user_id', $row->id)->orderBy('id')->get()->each(fn ($p) => $p->source = 'payment_logs')
            : collect();
        // The second Credo flow, matched the way the payments step matches it.
        if ($row !== null && $legacy->getSchemaBuilder()->hasTable('enrollments')) {
            $rowEmail = LegacyValues::email($row->email ?? null);
            $legacy->table('enrollments')
                ->where(fn ($w) => $w->when(trim((string) ($row->reg_number ?? '')) !== '', fn ($x) => $x->whereRaw('UPPER(TRIM(reg_number)) = ?', [Str::upper(trim((string) $row->reg_number))]))
                    ->when($rowEmail !== null, fn ($x) => $x->orWhereRaw('LOWER(TRIM(email)) = ?', [$rowEmail]))
                    ->when(trim((string) ($row->reg_number ?? '')) === '' && $rowEmail === null, fn ($x) => $x->whereRaw('1 = 0')))
                ->orderBy('id')->get()
                ->each(function ($e) use ($payments) {
                    $payments->push((object) ['id' => $e->id, 'source' => 'enrollments', 'payment_type' => $e->paying_for, 'amount' => $e->amount, 'reference' => $e->reference,
                        'status' => \App\Modules\LegacyMigration\Steps\PaymentsStep::enrolmentPaid($e) ? 'paid' : 'not paid', 'academic_session' => $e->academic_session, 'created_at' => $e->created_at]);
                });
        }
        // Verbatim old rows of this person kept by the archive step.
        $archived = collect();
        if ($row !== null) {
            $archived = DB::table('legacy_archive_rows')->where('legacy_table', $source)->where('legacy_id', (string) $row->id)->get();
            if ($source === 'application_payments') {
                $archived = $archived->concat(DB::table('legacy_archive_rows')->where('legacy_table', 'application_forms')
                    ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(data, '$.user_id')) = ?", [(string) $row->id])->get());
            }
        }

        $legacyPart = $row ? [
            'source' => $source,
            'id' => $row->id,
            'name' => trim(($row->first_name ?? '') . ' ' . ($row->other_name ?? '') . ' ' . ($row->last_name ?? '')),
            'email' => $row->email,
            'regNumber' => $row->reg_number,
            'role' => $row->role ?? null,
            'admissionStatus' => $row->admission_status ?? null,
            'level' => $row->level ?? null,
            'academicSession' => $row->current_academic_session ?? $row->academic_session ?? null,
            'paymentStatuses' => [
                'application' => $row->application_payment_status ?? null,
                'acceptance' => $row->acceptance_fee_payment_status ?? null,
                'tuition' => $row->tuition_payment_status ?? null,
            ],
            'tuitionAmountPaid' => (float) ($row->tuition_amount_paid ?? 0),
            'archivedRecords' => $archived->map(fn ($a) => ['table' => $a->legacy_table, 'id' => $a->legacy_id, 'data' => json_decode($a->data, true)])->values()->all(),
            'payments' => $payments->map(fn ($p) => [
                'id' => $p->id, 'source' => $p->source, 'type' => $p->payment_type, 'amount' => (float) $p->amount, 'reference' => $p->reference,
                'status' => $p->status, 'session' => $p->academic_session, 'createdAt' => $p->created_at,
            ])->all(),
        ] : null;

        $migrated = null;
        $checks = [];
        if ($userId !== null) {
            $user = DB::table('users')->where('id', $userId)->first();
            $student = DB::table('students')->where('user_id', $userId)->first();
            $moodle = DB::table('moodle_sync_users')->where('user_id', $userId)->first();
            $invoices = DB::table('invoices')->join('fee_types', 'fee_types.id', '=', 'invoices.fee_type_id')
                ->leftJoin('academic_sessions', 'academic_sessions.id', '=', 'invoices.session_id')
                ->where('invoices.user_id', $userId)->orderBy('invoices.id')
                ->get(['invoices.id', 'fee_types.name as fee', 'fee_types.category', 'academic_sessions.name as session', 'invoices.amount', 'invoices.amount_paid', 'invoices.status']);
            $migrated = [
                'userId' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'roles' => DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $userId)->pluck('roles.name')->all(),
                'isActive' => (bool) $user->is_active,
                'studentId' => $student?->id,
                'matricNumber' => $student?->matric_number,
                'programName' => $student ? DB::table('programs')->where('id', $student->program_id)->value('name') : null,
                'levelName' => $student ? DB::table('levels')->where('id', $student->current_level_id)->value('name') : null,
                'invoices' => $invoices->map(fn ($i) => [
                    'id' => $i->id, 'feeType' => $i->fee, 'session' => $i->session, 'amount' => (float) $i->amount,
                    'amountPaid' => (float) $i->amount_paid, 'status' => $i->status,
                ])->all(),
                'moodle' => ['linked' => $moodle !== null, 'moodleUserId' => $moodle?->moodle_user_id, 'moodleUsername' => $moodle?->moodle_username],
            ];

            $checks[] = ['label' => 'Account exists', 'ok' => true, 'detail' => "User #{$user->id}, signs in with {$user->email} or {$user->username}"];
            if ($row !== null) {
                $checks[] = ['label' => 'Password carried over', 'ok' => LegacyValues::isBcrypt($row->password) && $user->password_hash === $row->password,
                    'detail' => LegacyValues::isBcrypt($row->password) ? null : 'The old password was not bcrypt; they must use "Forgot password".'];
                foreach (['application' => ['application_payment_status', 'APPLICATION'], 'acceptance' => ['acceptance_fee_payment_status', 'ACCEPTANCE'], 'tuition' => ['tuition_payment_status', 'TUITION']] as $label => [$col, $cat]) {
                    $flag = Str::upper((string) ($row->{$col} ?? ''));
                    if (in_array($flag, ['FULLY_PAID', 'PART_PAID'], true)) {
                        $inv = $invoices->first(fn ($i) => $i->category === $cat && in_array($i->status, ['PAID', 'PARTIALLY_PAID'], true));
                        $checks[] = ['label' => ucfirst($label) . " fee ($flag) credited", 'ok' => $inv !== null,
                            'detail' => $inv ? "Invoice #{$inv->id} {$inv->status}, ₦" . number_format((float) $inv->amount_paid) . ' of ₦' . number_format((float) $inv->amount) : 'No paid invoice: they would be asked to pay again.'];
                    }
                }
            }
            if ($student !== null) {
                $checks[] = ['label' => 'Linked to Moodle', 'ok' => $moodle !== null, 'detail' => $moodle ? "Moodle user #{$moodle->moodle_user_id} ({$moodle->moodle_username})" : 'No Moodle link yet.'];
            }
        }

        $issues = $row !== null
            ? LegacyMigrationIssue::query()->where('legacy_table', $source)->where('legacy_id', (string) $row->id)->orderByDesc('id')->limit(50)->get()->map(fn ($i) => $this->issue($i))->all()
            : [];

        return ['query' => $q, 'legacy' => $legacyPart, 'migrated' => $migrated, 'checks' => $checks, 'issues' => $issues];
    }

    // ------------------------------------------------------------- schema

    /** Old database structure vs this app, column by column (config/legacy_schema_map.php). */
    public function schemaCompare(bool $measure = true): array
    {
        $legacy = DB::connection(config('legacy_migration.connection'));
        try {
            $legacy->getPdo();
        } catch (Throwable $e) {
            throw new LegacyMigrationException('LEGACY_DB_UNREACHABLE', 'Cannot reach the old database: ' . $e->getMessage(), [], 503);
        }

        $result = app(SchemaCompare::class)->compare($legacy, $measure);
        $result['archive'] = DB::table('legacy_archive_rows')->select('legacy_table', DB::raw('COUNT(*) as n'))->groupBy('legacy_table')->pluck('n', 'legacy_table')
            ->map(fn ($n) => (int) $n)->all();
        foreach ($result['tables'] as &$t) {
            $t['archivedRows'] = $result['archive'][$t['table']] ?? 0;
        }
        unset($t);

        return $result;
    }

    // ------------------------------------------------------------ payments

    public function paymentsSummary(): array
    {
        $row = fn ($q) => ['rows' => (int) (clone $q)->count(), 'amount' => (float) (clone $q)->sum('amount')];
        // Repeats removed by an admin (2026-11-29) are left out of every total.
        $base = DB::table('legacy_credo_payments')->where('import_status', '!=', 'REMOVED_DUPLICATE');
        $notImported = (clone $base)->whereNotIn('import_status', ['IMPORTED', 'ARCHIVED']);
        $byReason = (clone $notImported)->select('import_status', DB::raw('COUNT(*) as n'))->groupBy('import_status')->pluck('n', 'import_status')->map(fn ($n) => (int) $n);

        $byFeeType = DB::table('legacy_credo_payments as c')
            ->leftJoin('invoices as i', 'i.id', '=', 'c.invoice_id')
            ->leftJoin('fee_types as f', 'f.id', '=', 'i.fee_type_id')
            ->whereNotNull('c.fee_category')
            ->where('c.import_status', '!=', 'REMOVED_DUPLICATE')
            ->select(
                DB::raw("COALESCE(f.name, CONCAT(c.fee_category, ' (not imported)')) as fee"),
                DB::raw("SUM(CASE WHEN c.import_status NOT IN ('UNKNOWN_TYPE', 'NOT_PAID') THEN c.amount ELSE 0 END) as legacy_amount"),
                DB::raw("SUM(CASE WHEN c.import_status = 'IMPORTED' THEN c.amount ELSE 0 END) as imported_amount"),
                DB::raw('COUNT(DISTINCT c.user_id) as students'),
            )->groupBy('fee')->get();

        $mismatched = LegacyMigrationIssue::query()->where('code', 'PAID_TOTAL_MISMATCH')
            ->whereIn('run_id', LegacyMigrationRun::query()->where('step', 'payments')->select(DB::raw('MAX(id)')))
            ->distinct()->count('legacy_id');

        return [
            'credoArchived' => $row($base),
            'importedAsPaid' => $row((clone $base)->where('import_status', 'IMPORTED')),
            'notImported' => $row($notImported) + ['byReason' => (object) $byReason->all()],
            'byFeeType' => $byFeeType->map(fn ($r) => [
                'feeType' => $r->fee, 'legacyAmount' => (float) $r->legacy_amount, 'importedAmount' => (float) $r->imported_amount, 'students' => (int) $r->students,
            ])->all(),
            'mismatchedStudents' => $mismatched,
        ];
    }

    // ------------------------------------------------------------- helpers

    private function meta(LengthAwarePaginator $p): array
    {
        return ['currentPage' => $p->currentPage(), 'lastPage' => $p->lastPage(), 'perPage' => $p->perPage(), 'total' => $p->total()];
    }

}
