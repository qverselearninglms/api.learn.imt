<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * Payment routing (proposal, 2026-09-29) §1. A secret field has `value`
 * null and the real value in `value_encrypted`
 * (Crypt::encryptString/decryptString, re-encrypted automatically on any
 * APP_KEY rotation since Laravel always decrypts with the app's current
 * key). A plain field uses `value` directly — never encrypted, so it
 * stays readable/editable without a decrypt round-trip for things like
 * base_url that aren't actually sensitive.
 */
class GatewayCredential extends ApiModel
{
    protected $table = 'gateway_credentials';

    protected $casts = [
        'is_secret' => 'boolean',
    ];

    // Never serialize the encrypted blob — plainValue()/isSet() are the only intended readers.
    protected $hidden = ['value_encrypted'];

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }

    public function isSet(): bool
    {
        return $this->is_secret ? $this->value_encrypted !== null : ($this->value !== null && $this->value !== '');
    }

    public function plainValue(): ?string
    {
        if (! $this->is_secret) {
            return $this->value;
        }

        return $this->value_encrypted !== null ? Crypt::decryptString($this->value_encrypted) : null;
    }

    public function setPlainValue(?string $plain): void
    {
        if ($this->is_secret) {
            $this->value = null;
            $this->value_encrypted = $plain !== null && $plain !== '' ? Crypt::encryptString($plain) : null;

            return;
        }

        $this->value = $plain;
        $this->value_encrypted = null;
    }

    /** sandbox/payment-secrets/API_CONTRACTS.md §1 mask format — same as Setting::maskValue() elsewhere in this codebase. */
    public function maskedValue(): ?string
    {
        $plain = $this->plainValue();
        if ($plain === null || $plain === '') {
            return null;
        }

        if (preg_match('/^[a-z]{2,6}_(live|test)_(.+)$/i', $plain, $m) && strlen($m[2]) >= 4) {
            return substr($plain, 0, strpos($plain, $m[2])) . '••••' . substr($m[2], -4);
        }

        if (strlen($plain) >= 12) {
            return '••••' . substr($plain, -4);
        }

        return '••••';
    }
}
