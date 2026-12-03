<?php

namespace App\Modules\InstanceReset;

use App\Models\InstanceReset\InstanceResetPreview;
use App\Models\InstanceReset\InstanceResetRun;
use App\Models\InstanceReset\InstanceResetState;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\InstanceReset\Exceptions\InstanceResetException;
use App\Modules\InstanceReset\Jobs\InstanceResetJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instance reset (proposal, 2026-10-05) — the business logic behind all 6
 * routes. API_CONTRACTS.md §1.2's check order is followed exactly in
 * assertActionable()/preview()/run()/lock() below, so a caller always sees
 * the most fundamental problem first.
 */
class InstanceResetService
{
    public function __construct(
        private readonly ClosureResolver $resolver,
        private readonly InstanceResetMoodleService $moodle,
        private readonly AuditService $audit,
    ) {
    }

    public function institutionName(): string
    {
        $name = DB::table('settings')->where('key', 'university_name')->value('value');

        return $name !== null && $name !== '' ? $name : config('app.name', 'New Institution');
    }

    /** @return array<string, mixed> Status shape, API_CONTRACTS.md §2. */
    public function status(): array
    {
        $state = InstanceResetState::singleton();
        $info = $this->moodle->siteInfo();

        $activeRun = null;
        if ($state->active_run_id !== null) {
            $run = InstanceResetRun::query()->find($state->active_run_id);
            if ($run !== null && ! $run->isTerminal()) {
                $activeRun = ['id' => $run->id, 'status' => $run->status];
            }
        }

        $lastRun = InstanceResetRun::query()->whereIn('status', ['completed', 'failed', 'partially_failed'])->orderByDesc('started_at')->first();

        return [
            'enabled' => (bool) config('instance_reset.enabled'),
            'locked' => (bool) $state->locked,
            'lockedAt' => optional($state->locked_at)?->toISOString(),
            'lockedBy' => $state->locked_by_user_id !== null ? ['id' => $state->locked_by_user_id, 'name' => $state->locked_by_name] : null,
            'institutionName' => $this->institutionName(),
            'moodle' => [
                'configured' => ! empty(config('moodle.base_url')) && ! empty(config('moodle.api_token')),
                'reachable' => $info['reachable'],
                'siteUrl' => $info['siteUrl'] ?? (config('moodle.base_url') ?: null),
            ],
            'activeRun' => $activeRun,
            'lastRun' => $lastRun !== null ? $this->serializeRunSummary($lastRun) : null,
        ];
    }

    /** @return list<array<string, mixed>> ResetGroup shapes, API_CONTRACTS.md §4. */
    public function groups(): array
    {
        ResetCatalogue::assertConsistent();
        $info = $this->moodle->siteInfo();
        $out = [];
        foreach (ResetCatalogue::groups() as $g) {
            $tables = ResetCatalogue::tablesInGroup($g['key']);
            $tableRows = [];
            $total = 0;
            foreach (ReferenceGraph::deletionOrder($tables) as $t) {
                $count = $t === 'users' ? count($this->resolver->usersToDelete([$g['key']])) : $this->resolver->tableRowCount($t);
                $total += $count;
                $tableRows[] = ['name' => $t, 'rowCount' => $count, 'note' => null];
            }

            $out[] = [
                'key' => $g['key'],
                'label' => $g['label'],
                'description' => $g['description'],
                'order' => $g['order'],
                'dependsOn' => [],
                'cascadesTo' => ResetCatalogue::GROUP_CASCADES_TO[$g['key']] ?? [],
                'tables' => $tableRows,
                'moodle' => $g['key'] === 'lms' ? ['entities' => $this->moodle->previewCounts($tables)] : null,
                'preserved' => [],
                'totalRows' => $total,
            ];
        }

        return $out;
    }

    /** @param list<string>|'all' $groups @return array<string, mixed> Preview shape, API_CONTRACTS.md §5. */
    public function preview(User $actor, array|string $groups): array
    {
        $this->assertActionable();

        $allKeys = array_column(ResetCatalogue::groups(), 'key');
        $requested = $groups === 'all' ? $allKeys : $groups;

        $unknown = array_diff($requested, $allKeys);
        if ($requested === [] || $unknown !== []) {
            throw InstanceResetException::make('VALIDATION', 'Unknown or empty group selection.', ['field' => 'groups'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $closure = $this->resolver->resolveGroups($requested);
        $survivors = $closure['survivorUserIds'];

        if ($survivors === [] || ! in_array($actor->id, $survivors, true)) {
            throw InstanceResetException::make('VALIDATION', "The reset needs at least one surviving super_admin account, and you must be one of them.", ['field' => 'groups'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        ResetCatalogue::assertConsistent();
        $deleteUserIds = $this->resolver->usersToDelete($closure['resolvedGroups']);
        $tables = [];
        $totalRows = 0;
        foreach ($closure['tables'] as $t) {
            $count = match (true) {
                $t === 'users' => count($deleteUserIds),
                in_array($t, ResetCatalogue::RESET_PARTIAL_TABLES, true) => $this->partialRowCount($t, $deleteUserIds),
                default => $this->resolver->tableRowCount($t),
            };
            if ($count === 0 && ResetCatalogue::classOf($t) !== ResetCatalogue::CLASS_RESET) {
                continue;
            }
            $tables[] = ['name' => $t, 'group' => ResetCatalogue::groupOf($t), 'rowCount' => $count];
            $totalRows += $count;
        }

        $moodleCounts = $this->moodle->previewCounts($closure['tables']);
        $warnings = $this->buildWarnings($closure, $totalRows);

        $preview = InstanceResetPreview::query()->create([
            'id' => (string) Str::uuid(),
            'created_by_user_id' => $actor->id,
            'requested_groups' => $requested,
            'resolved_groups' => $closure['resolvedGroups'],
            'is_clear_all' => $groups === 'all' || count($requested) === count($allKeys),
            'tables' => $tables,
            'moodle' => $moodleCounts,
            'survivor_user_ids' => $survivors,
            'total_rows' => $totalRows,
            'warnings' => $warnings,
            'expires_at' => now()->addMinutes((int) config('instance_reset.preview_ttl_minutes')),
        ]);

        return $this->serializePreview($preview);
    }

    /** API_CONTRACTS.md §6. @return array<string, mixed> RunSummary. */
    public function createRun(User $actor, string $previewId, string $confirmation, string $password): array
    {
        $this->assertActionable();

        /** @var InstanceResetPreview|null $preview */
        $preview = InstanceResetPreview::query()->where('id', $previewId)->where('created_by_user_id', $actor->id)->first();
        if ($preview === null) {
            throw InstanceResetException::make('VALIDATION', 'Unknown preview.', ['field' => 'previewId'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $institutionName = $this->institutionName();
        if (trim($confirmation) !== $institutionName) {
            throw InstanceResetException::make('CONFIRMATION_MISMATCH', 'The confirmation text does not match the institution name.', [], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rateLimitKey = 'instance-reset-password:' . $actor->id;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw InstanceResetException::make('TOO_MANY_ATTEMPTS', 'Too many failed attempts. Try again later.', [], Response::HTTP_TOO_MANY_REQUESTS);
        }
        if (! Hash::check($password, $actor->password_hash)) {
            RateLimiter::hit($rateLimitKey, 900);
            throw InstanceResetException::make('INVALID_PASSWORD', 'That password is incorrect.', [], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        RateLimiter::clear($rateLimitKey);

        if ($preview->isExpired() || $preview->isConsumed()) {
            throw InstanceResetException::make('PREVIEW_EXPIRED', 'This preview has expired or was already used. Preview again to see what will be deleted.', [], Response::HTTP_CONFLICT);
        }

        $fresh = $this->resolver->resolveGroups($preview->requested_groups === ['all'] ? array_column(ResetCatalogue::groups(), 'key') : $preview->requested_groups);
        if ($fresh['survivorUserIds'] !== $preview->survivor_user_ids || $fresh['resolvedGroups'] !== $preview->resolved_groups) {
            throw InstanceResetException::make('PREVIEW_STALE', 'The data changed since the preview. Preview again to see what will be deleted.', [], Response::HTTP_CONFLICT);
        }

        return DB::transaction(function () use ($actor, $preview, $confirmation) {
            $state = InstanceResetState::singleton();
            if ($state->active_run_id !== null) {
                $activeRun = InstanceResetRun::query()->find($state->active_run_id);
                if ($activeRun !== null && ! $activeRun->isTerminal()) {
                    throw InstanceResetException::make('RUN_IN_PROGRESS', 'A reset is already in progress.', [], Response::HTTP_CONFLICT);
                }
            }

            $preview->refresh();
            if ($preview->isConsumed()) {
                throw InstanceResetException::make('PREVIEW_EXPIRED', 'This preview was already used by another run.', [], Response::HTTP_CONFLICT);
            }

            /** @var InstanceResetRun $run */
            $run = InstanceResetRun::query()->create([
                'preview_id' => $preview->id,
                'status' => 'queued',
                'requested_groups' => $preview->requested_groups,
                'resolved_groups' => $preview->resolved_groups,
                'is_clear_all' => $preview->is_clear_all,
                'total_rows' => $preview->total_rows,
                'deleted_rows' => 0,
                'started_by_user_id' => $actor->id,
                'started_by_name' => trim($actor->first_name . ' ' . $actor->last_name) ?: $actor->username,
                'confirmation_text' => $confirmation,
                'survivor_user_ids' => $preview->survivor_user_ids,
                'started_at' => now(),
            ]);

            $preview->update(['consumed_at' => now(), 'consumed_by_run_id' => $run->id]);
            $state->update(['active_run_id' => $run->id]);

            InstanceResetJob::dispatch($run->id)->afterResponse();

            return $this->serializeRunSummary($run);
        });
    }

    /** @return array<string, mixed> RunDetail. */
    public function showRun(int $id): array
    {
        /** @var InstanceResetRun|null $run */
        $run = InstanceResetRun::query()->with('steps')->find($id);
        if ($run === null) {
            throw InstanceResetException::make('RUN_NOT_FOUND', "Reset run {$id} was not found.", [], Response::HTTP_NOT_FOUND);
        }

        return $this->serializeRunSummary($run) + ['steps' => $run->steps->map(fn ($s) => [
            'group' => $s->group_key, 'target' => $s->target, 'status' => $s->status,
            'deleted' => $s->deleted, 'total' => $s->total, 'error' => $s->error,
        ])->all()];
    }

    /** @return list<array<string, mixed>> list of RunSummary. */
    public function listRuns(): array
    {
        return InstanceResetRun::query()->orderByDesc('started_at')->get()->map(fn ($r) => $this->serializeRunSummary($r))->all();
    }

    /** @return array<string, mixed> Status, with locked:true. */
    public function lock(User $actor, string $confirmation, string $password): array
    {
        $state = InstanceResetState::singleton();
        if ($state->locked) {
            throw InstanceResetException::make('INSTANCE_LOCKED', 'This instance is already locked.', [], Response::HTTP_CONFLICT);
        }
        if ($state->active_run_id !== null) {
            $activeRun = InstanceResetRun::query()->find($state->active_run_id);
            if ($activeRun !== null && ! $activeRun->isTerminal()) {
                throw InstanceResetException::make('RUN_IN_PROGRESS', 'A reset is already in progress.', [], Response::HTTP_CONFLICT);
            }
        }

        $institutionName = $this->institutionName();
        if (trim($confirmation) !== $institutionName) {
            throw InstanceResetException::make('CONFIRMATION_MISMATCH', 'The confirmation text does not match the institution name.', [], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rateLimitKey = 'instance-reset-password:' . $actor->id;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw InstanceResetException::make('TOO_MANY_ATTEMPTS', 'Too many failed attempts. Try again later.', [], Response::HTTP_TOO_MANY_REQUESTS);
        }
        if (! Hash::check($password, $actor->password_hash)) {
            RateLimiter::hit($rateLimitKey, 900);
            throw InstanceResetException::make('INVALID_PASSWORD', 'That password is incorrect.', [], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        RateLimiter::clear($rateLimitKey);

        $state->update([
            'locked' => true, 'locked_at' => now(), 'locked_by_user_id' => $actor->id,
            'locked_by_name' => trim($actor->first_name . ' ' . $actor->last_name) ?: $actor->username,
        ]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'INSTANCE_LOCKED', 'entityType' => 'InstanceResetState', 'entityId' => 1, 'newValues' => ['lockedAt' => now()->toISOString()]]);

        return $this->status();
    }

    /** API_CONTRACTS.md §1.2 steps 1-3 — read guards shared by preview/run/lock. */
    private function assertActionable(): void
    {
        $state = InstanceResetState::singleton();
        if (! config('instance_reset.enabled')) {
            throw InstanceResetException::make('RESET_DISABLED', 'Instance reset is not enabled on this server.', [], Response::HTTP_CONFLICT);
        }
        if ($state->locked) {
            throw InstanceResetException::make('INSTANCE_LOCKED', 'This instance has been marked live and can no longer be reset.', [], Response::HTTP_CONFLICT);
        }
        if ($state->active_run_id !== null) {
            $activeRun = InstanceResetRun::query()->find($state->active_run_id);
            if ($activeRun !== null && ! $activeRun->isTerminal()) {
                throw InstanceResetException::make('RUN_IN_PROGRESS', 'A reset is already in progress.', [], Response::HTTP_CONFLICT);
            }
        }
    }

    private function buildWarnings(array $closure, int $totalRows): array
    {
        $warnings = [];
        if ($totalRows === 0) {
            $warnings[] = 'Nothing to delete: the selected groups are already empty.';
        }

        $moodleConfigured = ! empty(config('moodle.base_url')) && ! empty(config('moodle.api_token'));
        $touchesMoodle = array_intersect($closure['resolvedGroups'], ['lms']) !== [];
        if ($touchesMoodle) {
            if (! $moodleConfigured) {
                $warnings[] = 'Moodle is not configured: nothing will be deleted in Moodle; the portal\'s Moodle links will still be cleared.';
            } else {
                $info = $this->moodle->siteInfo();
                if (! $info['reachable']) {
                    $warnings[] = 'Moodle is unreachable: Moodle entities will be skipped and reported.';
                } else {
                    $missingFns = array_unique(array_values(InstanceResetMoodleService::requiredFunctions()));
                    foreach ($missingFns as $fn) {
                        if (! in_array($fn, $info['enabledFunctions'], true)) {
                            $warnings[] = "The Moodle token cannot call {$fn}: the matching delete step(s) will be skipped.";
                        }
                    }
                }
                $warnings[] = 'Moodle is not backed up by the portal. Take a Moodle backup before you start.';
            }
        }

        if (in_array('institution-config', $closure['resolvedGroups'], true)) {
            $warnings[] = 'The institution name will be reset to "New Institution". Use that name to confirm the next reset or the go-live lock.';
        }

        return $warnings;
    }

    private function serializePreview(InstanceResetPreview $p): array
    {
        return [
            'previewId' => $p->id,
            'expiresAt' => $p->expires_at->toISOString(),
            'requestedGroups' => $p->requested_groups,
            'resolvedGroups' => $p->resolved_groups,
            'tables' => $p->tables,
            'moodle' => $p->moodle,
            'preserved' => ['superAdminAccounts' => count($p->survivor_user_ids), 'notes' => $this->preservedNotes($p->resolved_groups)],
            'totalRows' => $p->total_rows,
            'warnings' => $p->warnings,
        ];
    }

    private function serializeRunSummary(InstanceResetRun $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'requestedGroups' => $r->requested_groups,
            'resolvedGroups' => $r->resolved_groups,
            'totalRows' => $r->total_rows,
            'deletedRows' => $r->deleted_rows,
            'startedAt' => $r->started_at?->toISOString(),
            'finishedAt' => $r->finished_at?->toISOString(),
            'startedBy' => ['id' => $r->started_by_user_id, 'name' => $r->started_by_name],
            'backupRef' => $r->backup_ref,
            'error' => $r->error,
        ];
    }

    private function preservedNotes(array $resolvedGroups): array
    {
        return [
            'Admission process and form (steps and questions), admission cycles and sequence rules',
            'Academic structure (major programmes, faculties, departments, programmes, courses, sessions, semesters)',
            'Finance configuration (fee types, gateways and credentials, settlement accounts, split rules)',
            'Hostels, blocks, rooms and venues',
            'Settings, feature switches, notification templates, levels and grading schemes',
            'Roles & permissions',
            'super_admin accounts and their role grants',
            'Location data (countries, states, LGAs)',
            'Feature catalogue',
        ];
    }

    /** Rows of a RESET_PARTIAL_TABLES table that belong to the accounts being deleted. @param list<int> $userIds */
    private function partialRowCount(string $table, array $userIds): int
    {
        if ($userIds === [] || ! DB::getSchemaBuilder()->hasTable($table)) {
            return 0;
        }
        $q = DB::table($table);

        return (int) ($table === 'personal_access_tokens'
            ? $q->where('tokenable_type', User::class)->whereIn('tokenable_id', $userIds)
            : $q->whereIn('user_id', $userIds))->count();
    }
}
