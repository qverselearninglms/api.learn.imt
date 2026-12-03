<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GradeAdjustment extends ApiModel
{
    protected $table = 'grade_adjustments';

    protected $casts = [
        'value' => 'decimal:2',
        'applied_delta' => 'decimal:2',
        'before_value' => 'decimal:2',
        'after_value' => 'decimal:2',
        'capped' => 'boolean',
    ];

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(GradeAdjustmentBatch::class, 'batch_id');
    }

    /** ADD_MARKS/ADD -> 'ADD'; SET_MISSING/SET -> 'SET'. */
    public function mode(): string
    {
        return in_array($this->type, ['ADD_MARKS', 'ADD'], true) ? 'ADD' : 'SET';
    }
}
