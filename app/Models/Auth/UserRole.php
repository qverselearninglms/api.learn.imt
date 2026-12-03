<?php

namespace App\Models\Auth;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserRole extends ApiModel
{
    protected $table = 'user_roles';
    public $timestamps = false;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** Major-Program Scoping, README.md §4.C — null = unscoped grant (SUPER_ADMIN's permanent state). */
    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }
}
