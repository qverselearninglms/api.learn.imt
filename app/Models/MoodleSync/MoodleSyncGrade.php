<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncGrade extends ApiModel
{
    protected $table = 'moodle_sync_grades';

    protected $casts = [
        'graded_at' => 'datetime',
        'last_sync_at' => 'datetime',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncCourse::class, 'moodle_sync_course_id');
    }

    public function syncUser(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncUser::class, 'moodle_sync_user_id');
    }
}
