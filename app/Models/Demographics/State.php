<?php

namespace App\Models\Demographics;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class State extends ApiModel
{
    protected $table = 'states';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function localGovernments(): HasMany
    {
        return $this->hasMany(LocalGovernment::class);
    }
}
