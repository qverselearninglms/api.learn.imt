<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cohort extends ApiModel
{
    protected $table = 'cohorts';

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'exam_window_start' => 'date',
        'exam_window_end' => 'date',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class, 'current_cohort_id');
    }
}
