<?php

namespace App\Models\Course;

use App\Models\ApiModel;
use App\Models\User\Lecturer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseOfferingLecturer extends ApiModel
{
    protected $table = 'course_offering_lecturers';
    public $timestamps = false;

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'offering_id');
    }

    public function lecturer(): BelongsTo
    {
        return $this->belongsTo(Lecturer::class);
    }
}
