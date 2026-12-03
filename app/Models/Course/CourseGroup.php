<?php

namespace App\Models\Course;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A course group (2026-11-28), e.g. General Studies: courses every programme
 * of a major programme takes (CourseGroupService).
 */
class CourseGroup extends ApiModel
{
    protected $table = 'course_groups';

    protected $casts = [
        'required_for_direct_entry' => 'boolean',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(CourseGroupCategory::class);
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }
}
