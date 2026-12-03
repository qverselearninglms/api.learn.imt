<?php

namespace App\Models\Hostel;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelRoom extends ApiModel
{
    protected $table = 'hostel_rooms';

    protected $casts = [
        'is_available' => 'boolean',
    ];

    public function block(): BelongsTo
    {
        return $this->belongsTo(HostelBlock::class, 'block_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(HostelAllocation::class, 'room_id');
    }
}
