<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payment routing (proposal, 2026-09-29) §4. */
class SplitRuleEntry extends ApiModel
{
    protected $table = 'split_rule_entries';

    public $timestamps = false;

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function splitRule(): BelongsTo
    {
        return $this->belongsTo(SplitRule::class);
    }

    public function settlementAccount(): BelongsTo
    {
        return $this->belongsTo(SettlementAccount::class);
    }
}
