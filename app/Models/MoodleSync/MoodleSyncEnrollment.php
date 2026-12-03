<?php

namespace App\Models\MoodleSync;

use App\Models\Enrollment\StudentEnrollment;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncEnrollment extends ApiModel
{
    protected $table = 'moodle_sync_enrollments';

    protected $casts = [
        'last_sync_at' => 'datetime',
    ];

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'enrollment_id');
    }

    public function syncUser(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncUser::class, 'moodle_sync_user_id');
    }

    public function syncCourse(): BelongsTo
    {
        return $this->belongsTo(MoodleSyncCourse::class, 'moodle_sync_course_id');
    }
}
