<?php

namespace App\Models\MoodleSync;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MoodleSyncCohort extends ApiModel
{
    protected $table = 'moodle_sync_cohorts';

    protected $casts = [
        'last_sync_at' => 'datetime',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(MoodleSyncCohortMember::class);
    }
}
