<?php

namespace App\Models\Demographics;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocalGovernment extends ApiModel
{
    protected $table = 'local_governments';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }
}
