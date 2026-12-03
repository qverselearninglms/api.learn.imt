<?php

namespace App\Models\LegacyMigration;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyMigrationIssue extends ApiModel
{
    public $timestamps = false;

    protected $table = 'legacy_migration_issues';

    protected $casts = [
        'context' => 'array',
        'resolved_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
