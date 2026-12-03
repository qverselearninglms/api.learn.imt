<?php

namespace App\Models\Hostel;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Hostel extends ApiModel
{
    protected $table = 'hostels';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function blocks(): HasMany
    {
        return $this->hasMany(HostelBlock::class, 'hostel_id');
    }
}
