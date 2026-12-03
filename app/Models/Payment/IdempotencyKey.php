<?php

namespace App\Models\Payment;

use App\Models\ApiModel;

/** One Idempotency-Key per user on the payment initiate routes — see EnsureIdempotentRequest (2026-10-10). */
class IdempotencyKey extends ApiModel
{
    protected $table = 'idempotency_keys';

    public $timestamps = false;

    protected $casts = [
        'response_body' => 'array',
        'created_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
