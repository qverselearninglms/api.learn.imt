<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradeScale extends ApiModel
{
    protected $table = 'grade_scales';

    public function gradingScheme(): BelongsTo
    {
        return $this->belongsTo(GradingScheme::class);
    }

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class);
    }
}

