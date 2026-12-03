<?php

namespace App\Models\InstanceReset;

use App\Models\ApiModel;

class InstanceResetPreview extends ApiModel
{
    protected $table = 'instance_reset_previews';
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;
    protected $casts = [
        'requested_groups' => 'array',
        'resolved_groups' => 'array',
        'is_clear_all' => 'boolean',
        'tables' => 'array',
        'moodle' => 'array',
        'survivor_user_ids' => 'array',
        'warnings' => 'array',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return now()->gt($this->expires_at);
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }
}
