<?php

namespace App\Models\LegacyMigration;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyMigrationRun extends ApiModel
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    protected $table = 'legacy_migration_runs';

    protected $casts = [
        'dry_run' => 'boolean',
        'cancel_requested' => 'boolean',
        'counts' => 'array',
        'issue_counts' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'heartbeat_at' => 'datetime',
        'records_tracked' => 'boolean',
        'reverted_at' => 'datetime',
        'revert_summary' => 'array',
        'scope' => 'array',
    ];

    /** Lower-cased emails this run is limited to, or null for the whole step. */
    public function selectedEmails(): ?array
    {
        $emails = $this->scope['emails'] ?? null;

        return is_array($emails) && $emails !== [] ? array_values($emails) : null;
    }

    /**
     * Already-migrated people whose status is brought up to date from the
     * old portal on this run (VALID action), lower-cased emails.
     */
    public function refreshEmails(): array
    {
        return array_values($this->scope['refresh'] ?? []);
    }

    /** The steps this run executes, in order: one, or several for a selected-people run. */
    public function stepsToRun(): array
    {
        $steps = $this->scope['steps'] ?? null;

        return is_array($steps) && $steps !== [] ? array_values($steps) : [$this->step];
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /** storage/app/legacy-migration/runs/<id>.log - the run's console output. */
    public function logPath(): string
    {
        return storage_path('app/legacy-migration/runs/' . $this->id . '.log');
    }
}
