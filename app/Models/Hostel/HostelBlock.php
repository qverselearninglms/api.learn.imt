<?php

namespace App\Models\Hostel;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelBlock extends ApiModel
{
    protected $table = 'hostel_blocks';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function hostel(): BelongsTo
    {
        return $this->belongsTo(Hostel::class, 'hostel_id');
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HostelRoom::class, 'block_id');
    }
}
