<?php

namespace App\Models\Auth;

use App\Models\ApiModel;

class PasswordReset extends ApiModel
{
    protected $table = 'password_resets';
    public $timestamps = false;

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];
}

