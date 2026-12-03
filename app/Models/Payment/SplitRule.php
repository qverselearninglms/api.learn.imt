<?php

namespace App\Models\Payment;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Payment routing (proposal, 2026-09-29) §4. */
class SplitRule extends ApiModel
{
    protected $table = 'split_rules';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Payment\FeeType::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(SplitRuleEntry::class)->orderBy('sort_order');
    }
}
