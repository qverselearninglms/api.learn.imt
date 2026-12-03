<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payment routing (proposal, 2026-09-29) §3 — one row per (settlement account, gateway) subaccount provisioning attempt. */
class SettlementAccountGatewayLink extends ApiModel
{
    protected $table = 'settlement_account_gateway_links';

    protected $casts = [
        'last_attempt_at' => 'datetime',
    ];

    public function settlementAccount(): BelongsTo
    {
        return $this->belongsTo(SettlementAccount::class);
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }
}
