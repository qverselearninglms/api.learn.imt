<?php

namespace App\Models\User;

use App\Models\Academic\Department;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Staff extends ApiModel
{
    protected $table = 'staff';

    protected $casts = [
        'date_of_birth' => 'datetime',
        'imported_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
