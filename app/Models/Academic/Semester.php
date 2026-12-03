<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use App\Models\Result\TermResultSummary;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Semester extends ApiModel
{
    protected $table = 'semesters';

    protected $casts = [
        'is_active' => 'boolean',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'registration_start' => 'datetime',
        'registration_end' => 'datetime',
        'locked_at' => 'datetime',
        'is_auto_semester' => 'boolean',
    ];

    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function academicUnit(): HasOne
    {
        return $this->hasOne(AcademicUnit::class);
    }

    public function termResults(): HasMany
    {
        return $this->hasMany(TermResultSummary::class);
    }

    public function lockedByUser(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'locked_by');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}
