<?php

namespace App\Models\Enrollment;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StudentEnrollment extends ApiModel
{
    protected $table = 'student_enrollments';

    protected $casts = [
        'enrolled_at' => 'datetime',
        'dropped_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'offering_id');
    }

    public function moodleSyncEnrollment(): HasOne
    {
        return $this->hasOne(MoodleSyncEnrollment::class, 'enrollment_id');
    }
}
