<?php

namespace App\Models\Payment;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payment routing (proposal, 2026-09-29) §2. `major_program_id: null` is the institution default row. */
class MajorProgramGatewayAssignment extends ApiModel
{
    protected $table = 'major_program_gateway_assignments';

    protected $casts = [
        'auto_failover' => 'boolean',
        'failover_active' => 'boolean',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }

    public function fallbackGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'fallback_gateway_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
