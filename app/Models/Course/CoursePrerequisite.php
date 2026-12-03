<?php

namespace App\Models\Course;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoursePrerequisite extends ApiModel
{
    protected $table = 'course_prerequisites';
    public $timestamps = false;

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function prerequisite(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'prerequisite_id');
    }
}
