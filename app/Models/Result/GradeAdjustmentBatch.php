<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use App\Models\Course\CourseOffering;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GradeAdjustmentBatch extends ApiModel
{
    protected $table = 'grade_adjustment_batches';

    protected $casts = [
        'target_params' => 'array',
        'value' => 'decimal:2',
        'approved_at' => 'datetime',
    ];

    public function offering(): BelongsTo
    {
        return $this->belongsTo(CourseOffering::class, 'course_offering_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(GradeAdjustment::class, 'batch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
