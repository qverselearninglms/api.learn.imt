<?php

namespace App\Models\Payment;

use App\Models\ApiModel;

/**
 * A signed gateway webhook, stored before processing (2026-10-10). Unique per
 * (gateway, transaction_ref, event_type): a retried delivery finds its row
 * and is answered from it, never processed twice. FAILED rows are retried by
 * payments:reconcile-pending.
 */
class GatewayWebhookEvent extends ApiModel
{
    protected $table = 'gateway_webhook_events';

    public $timestamps = false;

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
