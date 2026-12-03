<?php

namespace App\Models\Course;

use App\Models\Academic\Level;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Moodle category of a course group, with the level and semester its courses are in. */
class CourseGroupCategory extends ApiModel
{
    protected $table = 'course_group_categories';

    public function group(): BelongsTo
    {
        return $this->belongsTo(CourseGroup::class, 'course_group_id');
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }
}
