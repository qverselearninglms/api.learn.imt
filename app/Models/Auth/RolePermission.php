<?php

namespace App\Models\Auth;

use App\Models\ApiModel;

class RolePermission extends ApiModel
{
    protected $table = 'role_permissions';
    public $timestamps = false;
}

