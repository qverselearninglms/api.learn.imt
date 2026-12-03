<?php

namespace App\Models\Course;

use App\Models\Academic\Department;
use App\Models\Academic\Level;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Course extends ApiModel
{
    protected $table = 'courses';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function owningDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'owning_department_id');
    }

    public function prerequisites(): HasMany
    {
        return $this->hasMany(CoursePrerequisite::class, 'course_id');
    }

    public function offerings(): HasMany
    {
        return $this->hasMany(CourseOffering::class);
    }

    public function programCourses(): HasMany
    {
        return $this->hasMany(ProgramCourse::class);
    }

    /** Its course group (2026-11-28), e.g. General Studies; null for a departmental course. */
    public function courseGroup(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(CourseGroup::class);
    }

    /** Lecturers assigned to this course (2026-11-27), for every session. */
    public function lecturerAssignments(): HasMany
    {
        return $this->hasMany(CourseLecturer::class);
    }
}
