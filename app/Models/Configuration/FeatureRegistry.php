<?php

namespace App\Models\Configuration;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FeatureRegistry extends ApiModel
{
    use SoftDeletes;

    protected $table = 'feature_registry';

    protected $casts = [
        'dependencies' => 'array',
        'default_enabled' => 'boolean',
    ];

    public function flags(): HasMany
    {
        return $this->hasMany(FeatureFlag::class, 'feature', 'key');
    }
}
