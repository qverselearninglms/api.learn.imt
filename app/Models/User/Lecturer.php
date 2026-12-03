<?php

namespace App\Models\User;

use App\Models\Academic\Department;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lecturer extends ApiModel
{
    protected $table = 'lecturers';

    protected $casts = [
        'date_of_birth' => 'datetime',
        'imported_at' => 'datetime',
        'onboarding_progress' => 'array',
    ];

    /**
     * tutor_onboarding_workflow.md §5. Defaults to all-false rather than
     * null so every consumer (LecturerResource, the checklist endpoints)
     * can read the three keys unconditionally instead of null-checking.
     * Static so it's usable in a Lecturer::create([...]) array before an
     * instance exists.
     */
    public static function defaultOnboardingProgress(): array
    {
        return [
            'profileConfirmed' => false,
            'coursesConfirmed' => false,
            'firstAnnouncementPosted' => false,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The course offerings this lecturer/tutor is assigned to. */
    public function courseAssignments(): HasMany
    {
        return $this->hasMany(\App\Models\Course\CourseOfferingLecturer::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Lecturer->department is a direct FK — one hop shorter than Student's program->department chain. */
    public function scopeByFacultyName(Builder $query, string $facultyName): Builder
    {
        return $query->whereHas('department.faculty', fn(Builder $q) => $q->where('name', $facultyName));
    }

    public function scopeByDepartmentName(Builder $query, string $departmentName): Builder
    {
        return $query->whereHas('department', fn(Builder $q) => $q->where('name', $departmentName));
    }
}
