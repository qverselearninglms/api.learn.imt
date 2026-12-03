<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\Course\CourseOfferingLecturer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lecturer-side twin of MoodleSyncEnrollment — see the migration's own
 * docblock for why this is a separate table rather than a reuse of that
 * one. One row per CourseOfferingLecturer assignment.
 */
class MoodleSyncLecturerAssignment extends ApiModel
{
    protected $table = 'moodle_sync_lecturer_assignments';

    protected $casts = [
        'last_sync_at' => 'datetime',
    ];

    public function offeringLecturer(): BelongsTo
    {
        return $this->belongsTo(CourseOfferingLecturer::class, 'offering_lecturer_id');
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
