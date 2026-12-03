<?php

namespace App\Models\Content;

use App\Models\ApiModel;

class Announcement extends ApiModel
{
    protected $table = 'announcements';

    protected $casts = [
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
