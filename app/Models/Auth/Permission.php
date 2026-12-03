<?php

namespace App\Models\Auth;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends ApiModel
{
    protected $table = 'permissions';

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions');
    }
}
