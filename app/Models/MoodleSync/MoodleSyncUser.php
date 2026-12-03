<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncUser extends ApiModel
{
    protected $table = 'moodle_sync_users';

    protected $casts = [
        'last_sync_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
