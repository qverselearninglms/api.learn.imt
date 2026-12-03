<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncAssessment extends ApiModel
{
    protected $table = 'moodle_sync_assessments';

    protected $casts = [
        'due_date' => 'datetime',
        'is_visible' => 'boolean',
        'last_sync_at' => 'datetime',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncCourse::class, 'moodle_sync_course_id');
    }
}
