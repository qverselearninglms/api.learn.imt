<?php

namespace App\Models\Timetable;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExamSchedule extends ApiModel
{
    protected $table = 'exam_schedules';

    protected $casts = [
        'exam_date' => 'date',
        'invigilator_ids' => 'array',
    ];

    public function courseOffering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }
}
