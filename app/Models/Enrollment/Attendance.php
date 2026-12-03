<?php

namespace App\Models\Enrollment;

use App\Models\ApiModel;
use App\Models\Course\ClassSchedule;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends ApiModel
{
    protected $table = 'attendance';
    public $timestamps = false;

    protected $casts = [
        'attendance_date' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class, 'schedule_id');
    }
}
