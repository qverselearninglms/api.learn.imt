<?php

namespace App\Models\Course;

use App\Models\ApiModel;
use App\Models\User\Lecturer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lecturer assigned to a course (2026-11-27): they teach every offering of
 * it in a session that hasn't ended (CourseLecturerService).
 */
class CourseLecturer extends ApiModel
{
    protected $table = 'course_lecturers';

    protected $fillable = ['course_id', 'lecturer_id', 'role', 'assigned_by'];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function lecturer(): BelongsTo
    {
        return $this->belongsTo(Lecturer::class);
    }
}
