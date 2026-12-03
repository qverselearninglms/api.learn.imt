<?php

namespace App\Models\Timetable;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Venue extends ApiModel
{
    protected $table = 'venues';

    protected $casts = [
        'is_exam_hall' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function examSchedules(): HasMany
    {
        return $this->hasMany(ExamSchedule::class);
    }
}
