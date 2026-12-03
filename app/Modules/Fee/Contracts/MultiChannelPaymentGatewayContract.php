<?php

namespace App\Modules\Fee\Contracts;

/**
 * Optional capability, not part of the base PaymentGatewayContract every
 * gateway must implement — Credo only ever has one checkout flow, so
 * forcing it to stub out Transfer/Card would be dead code with no real
 * behavior. PaymentService checks `instanceof` before calling either
 * method here, and throws a clear error if the currently active gateway
 * doesn't implement it (currently only FcmbGatewayClient does).
 */
interface MultiChannelPaymentGatewayContract
{
    /**
     * Generates a dynamic virtual account for the payer to transfer into.
     * No card data involved — the lowest-risk of the three FCMB channels.
     *
     * @return array{accountNumber: string, accountName: string, bank: string, reference: string}
     */
    public function initializeTransfer(float $amount, string $reference, string $email, string $firstName, string $lastName): array;

    /**
     * $cardData is transient, in-memory only — {pan, cvv, expiryDate, pin}
     * straight from the request. Never persisted, never logged; encrypted
     * into FCMB's `cardAuth` field and discarded by the caller immediately
     * after this call returns. See FcmbGatewayClient::buildCardAuth() for
     * the encryption scheme.
     *
     * @param array{pan: string, cvv: string, expiryDate: string, pin: string} $cardData
     * @return array{status: string, action: ?string, authUrl: ?string, reference: string}
     */
    public function initializeCard(float $amount, string $reference, string $email, string $firstName, string $lastName, array $cardData, ?string $redirectUrl): array;

    /**
     * Follow-up step when initializeCard() returns action=OTP.
     *
     * @return array{status: string, action: ?string, message: ?string}
     */
    public function authenticateOtp(string $reference, string $otp): array;

    /**
     * Follow-up step to request a new OTP be sent, when the first one
     * expired or was never received.
     *
     * @return array{status: string, action: ?string, message: ?string}
     */
    public function resendOtp(string $reference): array;
}
