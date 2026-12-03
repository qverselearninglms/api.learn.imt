<?php

namespace App\Models\Course;

use App\Models\Academic\Program;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProgramCourse extends ApiModel
{
    protected $table = 'program_courses';

    protected $casts = [
        'is_required' => 'boolean',
    ];

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
