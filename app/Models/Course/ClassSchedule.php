<?php

namespace App\Models\Course;

use App\Models\ApiModel;
use App\Models\User\Lecturer;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassSchedule extends ApiModel
{
    protected $table = 'class_schedules';

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'offering_id');
    }

    public function lecturer(): BelongsTo
    {
        return $this->belongsTo(Lecturer::class);
    }
}
