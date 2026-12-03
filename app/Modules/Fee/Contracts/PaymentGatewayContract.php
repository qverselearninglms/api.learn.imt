<?php

namespace App\Modules\Fee\Contracts;

/**
 * Common shape both CredoGatewayClient and FcmbGatewayClient implement,
 * so PaymentService never has to know which gateway it's actually
 * talking to - PaymentGatewayResolver picks the concrete client, either
 * by the currently active gateway (initiatePayment()) or by whichever
 * gateway a specific Payment row was actually started on
 * (verifyPayment() - a payment must always be re-checked against the
 * gateway it began on, never "whatever's active now", since the active
 * gateway can be switched mid-flight from the super-admin end).
 */
interface PaymentGatewayContract
{
    /**
     * $payType (FCMB hosted-checkout.md's own field name) restricts the
     * hosted checkout page to a single channel — 'CARD' or 'TRANSFER'.
     * Omitted (null), FCMB's own docs say the page shows every available
     * option; CredoGatewayClient ignores it (Credo has no such concept).
     *
     * $splitConfiguration — payment routing (proposal, 2026-09-29) §7.
     * Already in the GATEWAY's own native shape (built by
     * SplitRuleService::buildSnapshot()'s per-provider mapping, not this
     * app's internal PERCENTAGE/FLAT representation) — each
     * implementation either sends it as-is on its own split field
     * (CredoGatewayClient's `splitConfiguration`) or ignores it entirely
     * if its provider doesn't support splits (FcmbGatewayClient). Null
     * when no split applies.
     *
     * @return array{authorizeUrl: string, reference: string}
     */
    /**
     * $details (2026-11-25), all optional: phone, serviceCode (the fee type's
     * own gateway service code), metadata (list of {name, value} shown on the
     * gateway's dashboard). A gateway uses what it supports and ignores the rest.
     *
     * @param  array{phone?: string|null, serviceCode?: string|null, metadata?: list<array{name: string, value: string}>}|null  $details
     */
    public function initializeCheckout(float $amount, string $reference, string $email, ?string $callbackUrl, string $firstName, string $lastName, ?string $payType = null, ?array $splitConfiguration = null, ?array $details = null): array;

    /**
     * $method is the Payment row's own `method` column (GATEWAY,
     * GATEWAY_TRANSFER, GATEWAY_CARD, ...) — FcmbGatewayClient uses it to
     * pick between its hash-authenticated hosted-checkout verify endpoint
     * and its Bearer-authenticated multi-channel one; CredoGatewayClient
     * ignores it (Credo only ever has one checkout flow). Optional and
     * defaulted for backward compatibility with existing call sites.
     *
     * code / message (2026-10-27): the gateway's own result code and wording
     * (e.g. "Transaction failed: card was declined"), null when it gave none —
     * stored on the payment and shown to the payer.
     *
     * @return array{status: string, amount: float|null, code?: string|null, message?: string|null, gatewayResponse: array}
     */
    public function verifyTransaction(string $reference, ?string $method = null): array;
}
