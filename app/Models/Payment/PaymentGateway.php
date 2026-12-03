<?php

namespace App\Models\Payment;

use App\Models\ApiModel;
use App\Models\User;
use App\Modules\Fee\Services\GatewayProviderCatalog;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Payment routing (proposal, 2026-09-29) §1-2. */
class PaymentGateway extends ApiModel
{
    use SoftDeletes;

    protected $table = 'payment_gateways';

    protected $casts = [
        'is_enabled' => 'boolean',
        'allow_test_payments' => 'boolean',
        'migrated_from_settings' => 'boolean',
        'health_checked_at' => 'datetime',
        'consecutive_ok' => 'integer',
        'consecutive_failed' => 'integer',
    ];

    public function credentials(): HasMany
    {
        return $this->hasMany(GatewayCredential::class, 'gateway_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Decrypted/plain value for one credential field, or null if unset. */
    public function credentialValue(string $field): ?string
    {
        return $this->credentials->firstWhere('field', $field)?->plainValue();
    }

    /** True when enabled and every `required` catalog field for this provider is set. */
    public function isReady(): bool
    {
        if (! $this->is_enabled) {
            return false;
        }

        $catalogEntry = GatewayProviderCatalog::find($this->provider);
        if ($catalogEntry === null) {
            return false;
        }

        foreach ($catalogEntry['credentialFields'] as $field) {
            if (! $field['required']) {
                continue;
            }
            $value = $this->credentialValue($field['field']);
            if ($value === null || $value === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Which environment the gateway really talks to, read from its base URL —
     * the admin-set `environment` label alone can't be trusted (a "LIVE" row
     * holding Credo demo credentials still sends payers to the demo checkout,
     * where no real money moves). Credo: api.credodemo.com is sandbox,
     * api.credocentral.com is live; an unset base URL means live.
     */
    public function effectiveEnvironment(): string
    {
        // TransactPay has one host for both modes; its keys say which (2026-10-14).
        if ($this->provider === 'transactpay') {
            return \App\Modules\Fee\Services\TransactPayGatewayClient::isTestKey($this->credentialValue('public_key'))
                || \App\Modules\Fee\Services\TransactPayGatewayClient::isTestKey($this->credentialValue('secret_key')) ? 'TEST' : 'LIVE';
        }

        $baseUrl = strtolower((string) $this->credentialValue('base_url'));

        return preg_match('/credodemo|sandbox|demo|staging|\btest/', $baseUrl) === 1 ? 'TEST' : 'LIVE';
    }

    /** The credential fields that decide this gateway's environment (see effectiveEnvironment()). */
    public static function environmentFields(string $provider): array
    {
        return $provider === 'transactpay' ? ['public_key', 'secret_key'] : ['base_url'];
    }

    public function isTestMode(): bool
    {
        return $this->environment === 'TEST' || $this->effectiveEnvironment() === 'TEST';
    }

    /**
     * Whether a TEST-mode gateway may take payments on a production server:
     * the portal's per-gateway "Allow test payments" switch (2026-10-13), or
     * the server-wide PAYMENTS_ALLOW_TEST_GATEWAY override.
     */
    public function testPaymentsAllowed(): bool
    {
        return (bool) $this->allow_test_payments || (bool) config('payments.allow_test_gateway');
    }

    /** True when payments through this gateway are refused right now for being in test mode. */
    public function testPaymentsBlocked(): bool
    {
        return $this->isTestMode() && app()->isProduction() && ! $this->testPaymentsAllowed();
    }

    public function supportsSplit(): bool
    {
        return (bool) (GatewayProviderCatalog::find($this->provider)['supportsSplit'] ?? false);
    }

    /** Payment routing (proposal, 2026-09-29) — whether a split entry needs a real provisioned subaccount before it's usable (false for Credo — see GatewayProviderCatalog's own docblock). */
    public function needsSubaccountProvisioning(): bool
    {
        return (bool) (GatewayProviderCatalog::find($this->provider)['needsSubaccountProvisioning'] ?? true);
    }

    public function isServerSupported(): bool
    {
        return (bool) (GatewayProviderCatalog::find($this->provider)['serverSupported'] ?? false);
    }
}
