<?php

namespace App\Models\Payment;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payment routing (proposal, 2026-09-29) §2. Append-only. */
class GatewayAssignmentHistory extends ApiModel
{
    protected $table = 'gateway_assignment_history';

    public $timestamps = false;

    protected $casts = [
        'changed_at' => 'datetime',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function fromGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'from_gateway_id');
    }

    public function toGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'to_gateway_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
