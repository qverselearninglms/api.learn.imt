<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Added 2026-09-22, direct request: "I want our payments table to show
 * all the logs about a payment, everything... showing the interaction
 * pattern, so we're sure the webhook is working before i revert to the
 * fcmb guys." One row per gateway interaction touchpoint (webhook
 * received, signature accepted/rejected, verify attempted/succeeded/
 * failed) — payment_id is nullable because a rejected-signature or
 * unrecognized-payload webhook call never resolves to a known Payment,
 * but the call itself still needs to be provably on record.
 */
class PaymentGatewayLog extends ApiModel
{
    protected $table = 'payment_gateway_logs';

    public $timestamps = false;

    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * Every call site (PaymentController's webhook handlers, PaymentService's
     * verifyPayment()) just wants "record this happened" — a static
     * passthrough here means neither has to carry any extra dependency to
     * do that. created_at is stamped explicitly rather than left to the
     * column's DB-level default so the returned instance already has it.
     *
     * @param array<string, mixed> $data
     */
    public static function record(array $data): self
    {
        return static::query()->create(array_merge(['created_at' => now()], $data));
    }
}
