<?php

namespace App\Models\Auth;

use App\Models\ApiModel;

class RefreshToken extends ApiModel
{
    protected $table = 'refresh_tokens';
    public $timestamps = false;

    protected $casts = [
        'expires_at' => 'datetime',
        'is_revoked' => 'boolean',
    ];
}

