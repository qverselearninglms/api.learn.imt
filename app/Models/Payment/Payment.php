<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends ApiModel
{
    protected $table = 'payments';

    /** Methods that go through a gateway (vs. offline methods an admin confirms). */
    public const GATEWAY_METHODS = ['GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD'];

    /** How long an open attempt's checkout link is reused before a retry starts a new one (2026-10-10). */
    public const ATTEMPT_TTL_MINUTES = 30;

    protected $casts = [
        'paid_at' => 'datetime',
        'verified_at' => 'datetime',
        'webhook_received_at' => 'datetime',
        'expires_at' => 'datetime',
        'split_snapshot' => 'array',
        'refund_due' => 'boolean',
        'is_test_mode' => 'boolean',
    ];

    /** Whether payments.session_id exists yet (checked once per process; true after the 2026-11-25 migration). */
    private static ?bool $hasSessionColumn = null;

    /**
     * The academic session a payment belongs to (2026-11-25): an applicant's
     * application, acceptance and tuition fees, their admission session;
     * any other payment made now, the active session; an older one, the
     * session whose dates contain the payment date
     * (PaymentSessionResolver), worked
     * out whenever a payment is saved without one or its payment date
     * changes. A session set by an admin (session_source ADMIN) is kept.
     */
    protected static function booted(): void
    {
        static::saving(function (Payment $payment) {
            self::$hasSessionColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('payments', 'session_id');
            if (! self::$hasSessionColumn || $payment->session_source === 'ADMIN') {
                return;
            }
            if ($payment->session_id === null || $payment->isDirty('paid_at') || $payment->isDirty('invoice_id')) {
                try {
                    [$sessionId, $source] = app(\App\Modules\Fee\Services\PaymentSessionResolver::class)->resolve($payment);
                    $payment->session_id = $sessionId;
                    $payment->session_source = $source;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Payment session could not be worked out', ['paymentId' => $payment->id, 'error' => $e->getMessage()]);
                }
            }
        });
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Academic\AcademicSession::class, 'session_id');
    }

    public function isGatewayMethod(): bool
    {
        return in_array($this->method, self::GATEWAY_METHODS, true);
    }

    /** An attempt whose checkout link can still be handed back on a retry. */
    public function isReusableAttempt(): bool
    {
        return $this->status === 'PENDING' && $this->checkout_url !== null && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * What happened to this payment, in words the payer understands
     * (2026-10-27) — the gateway's own reason whenever it gave one (e.g.
     * "Transaction failed: card was declined, please try with another
     * card"), so nobody is left guessing why a payment didn't go through.
     */
    public function outcomeMessage(): string
    {
        $reason = $this->gateway_response_message !== null && trim($this->gateway_response_message) !== ''
            ? rtrim(trim($this->gateway_response_message), '.') . '.'
            : null;

        return match ($this->status) {
            'COMPLETED' => $this->refund_due
                ? 'Payment received, but this fee was already paid, so the bursary will refund it.'
                : 'Payment received and confirmed.',
            'PENDING' => 'Waiting for the payment gateway to confirm this payment. Nothing has been applied to your fees yet.'
                . ($reason !== null ? " Gateway status: {$reason}" : ''),
            'FAILED' => match (true) {
                $this->review_reason === 'EXPIRED' => 'This payment attempt was never completed and has expired. Start a new payment.',
                $reason !== null => "The payment didn't go through. {$reason}",
                default => "The payment gateway reported this payment as unsuccessful. Start a new payment or try another card.",
            },
            'SUPERSEDED' => 'You started a newer payment for this fee, so this attempt was closed.',
            'REVIEW' => 'Your payment reached us but is on hold for the bursary to confirm ('
                . (self::REVIEW_REASON_TEXT[$this->review_reason] ?? 'it needs a manual check')
                . "). You don't need to pay again.",
            'REVERSED' => 'The payment gateway reversed this payment, so it no longer counts towards your fees. Contact the bursary before paying again.',
            'REFUNDED' => 'This payment was refunded.',
            default => "Payment status: {$this->status}.",
        };
    }

    /** Payer-facing wording for review_reason, used by outcomeMessage(). */
    private const REVIEW_REASON_TEXT = [
        'AMOUNT_MISMATCH' => 'the amount collected differs from the fee',
        'CURRENCY_MISMATCH' => 'it was paid in a different currency',
        'REFERENCE_MISMATCH' => "the gateway's reference didn't match this payment",
        'REVERSAL_DISPUTED' => 'the gateway reported a reversal that needs checking',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Payment routing (proposal, 2026-09-29) §5 — the exact gateway row this payment was started on. */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'gateway_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function gatewayLogs(): HasMany
    {
        return $this->hasMany(PaymentGatewayLog::class);
    }
}
