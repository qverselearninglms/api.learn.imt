<?php

namespace App\Models\MoodleSync;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleEnrollmentDrift extends ApiModel
{
    protected $table = 'moodle_enrollment_drift';

    protected $casts = [
        'snapshot' => 'array',
        'detected_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    protected $guarded = ['id', 'live_key'];

    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }

    public function studentEnrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function portalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_user_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
