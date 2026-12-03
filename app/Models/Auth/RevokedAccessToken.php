<?php

namespace App\Models\Auth;

use App\Models\ApiModel;

class RevokedAccessToken extends ApiModel
{
    protected $table = 'revoked_access_tokens';
    protected $primaryKey = 'jti';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
