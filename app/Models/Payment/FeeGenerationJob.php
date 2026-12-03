<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeGenerationJob extends ApiModel
{
    protected $table = 'fee_generation_jobs';

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class);
    }
}
