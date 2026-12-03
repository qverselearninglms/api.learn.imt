<?php

namespace App\Models\Result;

use App\Models\Academic\Program;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradingScheme extends ApiModel
{
    protected $table = 'grading_schemes';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function gradeScales(): HasMany
    {
        return $this->hasMany(GradeScale::class);
    }

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class);
    }

    public function isCreditWeighted(): bool
    {
        return $this->scheme_type === 'CREDIT_WEIGHTED_GPA';
    }
}
