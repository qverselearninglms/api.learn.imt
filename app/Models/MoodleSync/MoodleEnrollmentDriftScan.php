<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleEnrollmentDriftScan extends ApiModel
{
    protected $table = 'moodle_enrollment_drift_scans';

    public $timestamps = false;

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
