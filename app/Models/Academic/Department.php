<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use App\Models\User\Lecturer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Department extends ApiModel
{
    protected $table = 'departments';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class);
    }

    public function lecturers(): HasMany
    {
        return $this->hasMany(Lecturer::class);
    }

    public function academicUnit(): HasOne
    {
        return $this->hasOne(AcademicUnit::class);
    }
}
