<?php

namespace App\Models\Configuration;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeatureFlag extends ApiModel
{
    protected $table = 'feature_flags';

    protected $casts = [
        'enabled' => 'boolean',
    ];

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function registry(): BelongsTo
    {
        return $this->belongsTo(FeatureRegistry::class, 'feature', 'key');
    }
}
