<?php

namespace App\Models\InstanceReset;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstanceResetRunStep extends ApiModel
{
    protected $table = 'instance_reset_run_steps';
    public $timestamps = false;
    protected $casts = ['detail' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function run(): BelongsTo
    {
        return $this->belongsTo(InstanceResetRun::class, 'run_id');
    }
}
