<?php

namespace App\Models\InstanceReset;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstanceResetRun extends ApiModel
{
    protected $table = 'instance_reset_runs';
    public $timestamps = true;
    protected $casts = [
        'requested_groups' => 'array',
        'resolved_groups' => 'array',
        'survivor_user_ids' => 'array',
        'is_clear_all' => 'boolean',
        'started_at' => 'datetime',
        'running_at' => 'datetime',
        'heartbeat_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function steps(): HasMany
    {
        return $this->hasMany(InstanceResetRunStep::class, 'run_id')->orderBy('seq');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'failed', 'partially_failed'], true);
    }
}
