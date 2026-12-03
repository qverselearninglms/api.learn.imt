<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncReconcilePreview extends ApiModel
{
    use HasUuids;

    protected $table = 'moodle_sync_reconcile_previews';
    public $timestamps = false;
    public $incrementing = false;
    protected $keyType = 'string';

    protected $casts = [
        'changes' => 'array',
        'expires_at' => 'datetime',
        'applied_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isApplied(): bool
    {
        return $this->applied_at !== null;
    }
}
