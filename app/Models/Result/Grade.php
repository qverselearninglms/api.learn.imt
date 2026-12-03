<?php

namespace App\Models\Result;

use App\Models\Academic\Semester;
use App\Models\ApiModel;
use App\Models\Course\Course;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Grade extends ApiModel
{
    protected $table = 'grades';

    protected $casts = [
        'approved_at' => 'datetime',
        'submitted_at' => 'datetime',
        'published_at' => 'datetime',
        'moodle_pulled_at' => 'datetime',
        'flags' => 'array',
        'moodle_drift' => 'array',
    ];

    public function adjustments(): HasMany
    {
        return $this->hasMany(GradeAdjustment::class);
    }

    public function gradingScheme(): BelongsTo
    {
        return $this->belongsTo(GradingScheme::class);
    }

    public function hasFlag(string $flag): bool
    {
        return in_array($flag, $this->flags ?? [], true);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function gradeScale(): BelongsTo
    {
        return $this->belongsTo(GradeScale::class);
    }
}
