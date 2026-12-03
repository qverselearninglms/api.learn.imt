<?php

namespace App\Models\Course;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\ApiModel;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCourse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CourseOffering extends ApiModel
{
    protected $table = 'course_offerings';

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function moodleSyncCourse(): HasOne
    {
        return $this->hasOne(MoodleSyncCourse::class, 'course_offering_id');
    }

    public function resultSheet(): HasOne
    {
        return $this->hasOne(\App\Models\Result\ResultSheet::class, 'course_offering_id');
    }

    public function academicSession(): BelongsTo
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function lecturers(): HasMany
    {
        return $this->hasMany(CourseOfferingLecturer::class, 'offering_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class, 'offering_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class, 'offering_id');
    }
}
