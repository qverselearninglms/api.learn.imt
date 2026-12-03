<?php

namespace App\Models\Demographics;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Country extends ApiModel
{
    protected $table = 'countries';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function states(): HasMany
    {
        return $this->hasMany(State::class);
    }
}
