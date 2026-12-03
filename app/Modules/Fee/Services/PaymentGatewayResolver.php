<?php

namespace App\Modules\Fee\Services;

use App\Models\Configuration\Setting;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Which gateway is "active" is switchable at runtime from the super-admin
 * end (PATCH /fees/gateway) via a single Setting row (group "payments",
 * key "active_gateway") — no redeploy needed, same DB-driven pattern
 * CredoGatewayClient/FcmbGatewayClient already use for their own
 * credentials. Defaults to "credo" (the only gateway that existed before
 * this) if the setting has never been set.
 */
class PaymentGatewayResolver
{
    public const CREDO = 'credo';
    public const FCMB = 'fcmb';
    public const TRANSACTPAY = 'transactpay';
    public const VALID_GATEWAYS = [self::CREDO, self::FCMB, self::TRANSACTPAY];

    public function __construct(
        private readonly CredoGatewayClient $credo,
        private readonly FcmbGatewayClient $fcmb,
    ) {
    }

    public function activeGatewayName(): string
    {
        return Setting::query()->where('group', 'payments')->where('key', 'active_gateway')->value('value') ?? self::CREDO;
    }

    public function active(): PaymentGatewayContract
    {
        return $this->resolve($this->activeGatewayName());
    }

    /**
     * Payment routing (proposal, 2026-09-29) — legacy, provider-name-only
     * resolution, kept for the pre-migration fallback and for code that
     * genuinely has nothing more specific than a provider name (the
     * `/fees/gateway` compatibility shim). Once at least one
     * `payment_gateways` row exists for $gatewayName, resolves to the
     * institution default's row if it matches, else the first enabled+
     * ready row of that provider — never a provider's singleton
     * credentials directly. Only when the table is empty (migration
     * 2026_10_01_000007 hasn't run) does this fall back to the original
     * Settings-group-backed singleton, so nothing breaks before an admin
     * has migrated.
     */
    public function resolve(string $gatewayName): PaymentGatewayContract
    {
        // Case-insensitive (2026-11-18): old-portal imports were stored as "CREDO".
        $gatewayName = strtolower(trim($gatewayName));
        if (! in_array($gatewayName, self::VALID_GATEWAYS, true)) {
            throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, "Unknown payment gateway \"{$gatewayName}\".");
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('payment_gateways') && PaymentGateway::query()->exists()) {
            $row = PaymentGateway::query()->where('provider', $gatewayName)->where('is_enabled', true)->orderByDesc('id')->first()
                ?? PaymentGateway::query()->where('provider', $gatewayName)->orderByDesc('id')->first();

            if ($row !== null) {
                return $this->resolveGateway($row);
            }
        }

        return match ($gatewayName) {
            self::CREDO => $this->credo,
            self::FCMB => $this->fcmb,
            // TransactPay only ever exists as a Payment Gateways row (no legacy Settings client).
            self::TRANSACTPAY => throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, 'TransactPay is not configured — add it on the Payment Gateways screen.'),
            default => throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, "Unknown payment gateway \"{$gatewayName}\"."),
        };
    }

    /** Row-based resolution — the correct call whenever a specific PaymentGateway row (not just a provider name) is already known, since two rows can share one provider with different credentials. */
    public function resolveGateway(PaymentGateway $gateway): PaymentGatewayContract
    {
        return match ($gateway->provider) {
            self::CREDO => new \App\Modules\Fee\Services\CredoGatewayClient($gateway),
            self::FCMB => new \App\Modules\Fee\Services\FcmbGatewayClient($gateway),
            self::TRANSACTPAY => new TransactPayGatewayClient($gateway),
            default => throw new HttpException(Response::HTTP_UNPROCESSABLE_ENTITY, "The provider \"{$gateway->provider}\" has no server client (GATEWAY_NOT_SUPPORTED)."),
        };
    }

    /**
     * Verify/reconcile/refund must always use the exact gateway a payment
     * was actually started on (API_CONTRACTS §7) — never whatever is
     * active/assigned right now. Falls back to provider-name resolution
     * for a payment that predates `gateway_id` (pre-migration) or whose
     * gateway row has since been hard-deleted from the DB directly
     * (soft-delete never does this — see PaymentGatewayAdminService).
     */
    public function resolveForPayment(Payment $payment): PaymentGatewayContract
    {
        if ($payment->gateway_id !== null) {
            $row = PaymentGateway::withTrashed()->find($payment->gateway_id);
            if ($row !== null) {
                return $this->resolveGateway($row);
            }
        }

        return $this->resolve($payment->gateway ?? self::CREDO);
    }
}
