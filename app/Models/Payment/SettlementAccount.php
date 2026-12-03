<?php

namespace App\Models\Payment;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Payment routing (proposal, 2026-09-29) §3. */
class SettlementAccount extends ApiModel
{
    use SoftDeletes;

    protected $table = 'settlement_accounts';

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function gatewayLinks(): HasMany
    {
        return $this->hasMany(SettlementAccountGatewayLink::class);
    }

    public function linkedSubaccountCodeFor(int $gatewayId): ?string
    {
        return $this->gatewayLinks->firstWhere('gateway_id', $gatewayId)?->subaccount_code;
    }

    public function isLinkedTo(int $gatewayId): bool
    {
        return $this->gatewayLinks->firstWhere('gateway_id', $gatewayId)?->status === 'LINKED';
    }
}
