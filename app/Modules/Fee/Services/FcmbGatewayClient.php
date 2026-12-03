<?php

namespace App\Modules\Fee\Services;

use App\Models\Configuration\Setting;
use App\Modules\Fee\Contracts\MultiChannelPaymentGatewayContract;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * FCMB "Clnx" gateway — docs.mikro.gitbook.io/clnx. Two genuinely separate
 * API families under one client, since PaymentGatewayResolver only knows
 * about one gateway per name:
 *
 * 1. Hosted checkout (initializeCheckout/verifyTransaction, confirmed
 *    2026-09-10) — hash-authenticated, no bearer token. Authenticity is
 *    proven by computing a SHA-512 hash locally from the request's own
 *    fields plus a shared secretKey, sending only the resulting hash — the
 *    secretKey itself never goes out on the wire.
 *
 * 2. Direct multi-channel (initializeTransfer/initializeCard/
 *    authenticateOtp/resendOtp, MultiChannelPaymentGatewayContract,
 *    confirmed 2026-09-11 against card.md, card-auth.md, transfer.md,
 *    authenticate-otp.md, api-token.md) — Bearer-token authenticated
 *    against a *different* base path (no "/public" segment). The bearer
 *    token itself is not static: POST /user/auth/token with a SHA-512
 *    hash(requestReference|secretKey) mints a short-lived JWT (~1hr),
 *    cached here rather than re-minted on every call.
 *
 * Amounts are plain Naira throughout — NOT kobo like Credo. Do not apply
 * the ×100/÷100 conversion CredoGatewayClient uses.
 */
class FcmbGatewayClient implements PaymentGatewayContract, MultiChannelPaymentGatewayContract
{
    private ?array $settings = null;

    /** Payment routing (proposal, 2026-09-29) §1 — see CredoGatewayClient's own docblock on this constructor for the full reasoning. */
    public function __construct(private readonly ?\App\Models\Payment\PaymentGateway $gateway = null)
    {
    }

    /**
     * $payType restricts the hosted checkout page to a single channel
     * ('CARD' or 'TRANSFER') — hosted-checkout.md: omitted, the page shows
     * every available option. Added 2026-09-27 after a report that the
     * page was landing on Transfer and auto-attempting it with no user
     * action; FCMB's own docs say an omitted payType shows a picker, not
     * an auto-submit, so that symptom doesn't match documented behavior
     * for either value — this gives a way to force CARD and rule the
     * transfer path out entirely while that's investigated with FCMB.
     *
     * @return array{authorizeUrl: string, reference: string}
     */
    /** $splitConfiguration is ignored — FCMB has no confirmed split-settlement support (catalog supportsSplit: false). */
    public function initializeCheckout(float $amount, string $reference, string $email, ?string $callbackUrl, string $firstName, string $lastName, ?string $payType = null, ?array $splitConfiguration = null, ?array $details = null): array
    {
        $secretKey = $this->requireSecretKey();

        // hosted-checkout.md "Hash Generation - Create Payment":
        // plain = amount|email|invoiceRequestReference|secretKey, SHA-512.
        // CONFIRMED 2026-09-11 against real sandbox credentials (the
        // earlier 2026-09-10 attempts were all against credentials FCMB
        // itself rejected outright with 401 "Invalid Access" regardless of
        // hash format, so nothing about the hash could be validated until
        // now): the plain PHP float-to-string cast ("100" for 100.0, no
        // forced decimals) is correct and gets a real 200 + paymentUrl.
        // The previously-tried number_format(...,2,...) ("100.00") gets
        // 401 "Hash is not valid" — do not reintroduce it.
        $amountForHash = (string) $amount;
        $hash = hash('sha512', "{$amountForHash}|{$email}|{$reference}|{$secretKey}");

        $body = [
            'amount' => $amount,
            'description' => "QHub payment {$reference}",
            'currency' => 'NGN',
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'invoiceRequestReference' => $reference,
            'hash' => $hash,
            'returnUrl' => $callbackUrl,
        ];
        if ($payType !== null) {
            $body['payType'] = $payType;
        }

        $response = $this->hostedRequest('post', '/pay', $body);

        $data = $response['data'] ?? [];

        return [
            'authorizeUrl' => $data['paymentUrl'] ?? '',
            'reference' => $reference,
        ];
    }

    /**
     * $method distinguishes which of the two API families to verify
     * against: null/GATEWAY (or anything not one of the direct-channel
     * values) uses the hash-authenticated hosted-checkout verify;
     * GATEWAY_TRANSFER/GATEWAY_CARD use the Bearer-authenticated direct
     * one. The direct API has no separately-documented "get transaction"
     * endpoint — this assumes the same /pay/{reference} resource, GET,
     * under the direct base with Bearer auth instead of a hash query
     * param (consistent with every other resource in this API being one
     * path shared across create/read). Flagged for live confirmation,
     * same as every other undocumented corner of this integration.
     *
     * @return array{status: string, amount: float|null, gatewayResponse: array}
     */
    public function verifyTransaction(string $reference, ?string $method = null): array
    {
        if (in_array($method, ['GATEWAY_TRANSFER', 'GATEWAY_CARD'], true)) {
            return $this->verifyDirectTransaction($reference);
        }

        $secretKey = $this->requireSecretKey();

        // hosted-checkout.md "Hash Generation - Get Transaction":
        // plain = invoiceRequestReference|secretKey, SHA-512.
        $hash = hash('sha512', "{$reference}|{$secretKey}");

        $response = $this->hostedRequest('get', '/pay/' . rawurlencode($reference) . '?hash=' . urlencode($hash));

        return $this->mapVerifyResponse($response);
    }

    private function verifyDirectTransaction(string $reference): array
    {
        $response = $this->directRequest('get', '/pay/' . rawurlencode($reference));

        return $this->mapVerifyResponse($response);
    }

    private function mapVerifyResponse(array $response): array
    {
        $data = $response['data'] ?? [];
        $succeeded = ($data['status'] ?? null) === 'SUCCESS' || ($data['statusCode'] ?? null) === '00';

        return [
            'status' => $succeeded ? 'success' : 'failed',
            'amount' => isset($data['amount']) ? (float) $data['amount'] : null,
            'code' => isset($data['statusCode']) ? (string) $data['statusCode'] : (isset($data['status']) ? (string) $data['status'] : null),
            'message' => $data['message'] ?? $data['statusMessage'] ?? $data['responseDescription'] ?? null,
            'gatewayResponse' => $data,
        ];
    }

    /**
     * transfer.md, confirmed 2026-09-11. Same /pay endpoint as
     * initializeCard(), distinguished by type:"transfer" — no card data
     * involved, so no cardAuth. Returns a dynamic virtual account for the
     * payer to transfer into.
     *
     * @return array{accountNumber: string, accountName: string, bank: string, reference: string}
     */
    public function initializeTransfer(float $amount, string $reference, string $email, string $firstName, string $lastName): array
    {
        $payload = [
            'amount' => $amount,
            'type' => 'transfer',
            'description' => "QHub payment {$reference}",
            'currency' => 'NGN',
            'invoiceRequestReference' => $reference,
            'customer' => ['firstName' => $firstName, 'lastName' => $lastName, 'email' => $email],
        ];

        if (($settlements = $this->settlements()) !== null) {
            $payload['settlements'] = $settlements;
        }

        $response = $this->directRequest('post', '/pay', $payload);
        $data = $response['data'] ?? [];

        return [
            'accountNumber' => $data['accountNumber'] ?? '',
            'accountName' => $data['accountName'] ?? '',
            'bank' => $data['bank'] ?? '',
            'reference' => $data['reference'] ?? $reference,
        ];
    }

    /**
     * card.md + card-auth.md, confirmed 2026-09-11. $cardData is transient,
     * in-memory only — never persisted or logged, discarded by the caller
     * the moment this call returns. See buildCardAuth() for the exact
     * encryption scheme.
     *
     * @param array{pan: string, cvv: string, expiryDate: string, pin: string} $cardData
     * @return array{status: string, action: ?string, authUrl: ?string, reference: string}
     */
    public function initializeCard(float $amount, string $reference, string $email, string $firstName, string $lastName, array $cardData, ?string $redirectUrl): array
    {
        $secretKey = $this->requireSecretKey();

        $payload = [
            'cardAuth' => $this->buildCardAuth($cardData, $secretKey),
            'amount' => $amount,
            'description' => "QHub payment {$reference}",
            'currency' => 'NGN',
            'type' => 'card',
            'invoiceRequestReference' => $reference,
            'customer' => ['firstName' => $firstName, 'lastName' => $lastName, 'email' => $email],
            'redirectUrl' => $redirectUrl,
        ];

        // card.md's own parameter table lists settlements as Mandatory
        // (transfer.md's equivalent field is Optional — it falls back to
        // "the configured settlements accounts" on FCMB's dashboard for
        // this business id). Fail here, before the request even goes out,
        // rather than send a request FCMB will reject for a reason that's
        // hard to see from a generic RuntimeException — and rather than
        // silently omit a field their own docs call mandatory.
        $settlements = $this->settlements();
        if ($settlements === null) {
            throw new RuntimeException('FCMB card payments need a settlement account — set fcmb_settlement_account in Settings (group "fcmb"). Card payments (card.md) document this as mandatory.');
        }
        $payload['settlements'] = $settlements;

        $response = $this->directRequest('post', '/pay', $payload);
        $data = $response['data'] ?? [];

        return [
            'status' => (string) ($data['status'] ?? 'PENDING'),
            'action' => $data['action'] ?? null,
            'authUrl' => $data['threeDSecure']['authUrl'] ?? $data['authUrl'] ?? null,
            'reference' => $data['reference'] ?? $reference,
        ];
    }

    /** authenticate-otp.md, confirmed 2026-09-11. Follow-up when initializeCard() returns action=OTP. */
    public function authenticateOtp(string $reference, string $otp): array
    {
        $response = $this->directRequest('post', '/pay/otp', [
            'otp' => $otp,
            'invoiceRequestReference' => $reference,
        ]);

        $data = $response['data'] ?? [];

        return [
            'status' => (string) ($data['status'] ?? ''),
            'action' => $data['action'] ?? null,
            'message' => $data['message'] ?? null,
        ];
    }

    /** authenticate-otp.md "Resend OTP", confirmed 2026-09-11. */
    public function resendOtp(string $reference): array
    {
        $response = $this->directRequest('post', '/pay/otp/resend', [
            'invoiceRequestReference' => $reference,
        ]);

        $data = $response['data'] ?? [];

        return [
            'status' => (string) ($data['status'] ?? ''),
            'action' => $data['action'] ?? null,
            'message' => $data['message'] ?? null,
        ];
    }

    /**
     * card-auth.md, confirmed 2026-09-11 (fetched the literal Node.js
     * example rather than trusting a summary, given this handles raw
     * card data): AES-256-GCM, key = PBKDF2-SHA256(password=secretKey,
     * a fresh random 16-byte salt, 310,000 iterations, 32-byte output).
     * Fresh random 12-byte IV per call. Final payload is
     * salt(16) . iv(12) . ciphertext . gcmTag(16), base64-encoded.
     * Plaintext is a JSON object of exactly {pan, pin, cvv, expiryDate}.
     *
     * @param array{pan: string, cvv: string, expiryDate: string, pin: string} $cardData
     */
    private function buildCardAuth(array $cardData, string $secretKey): string
    {
        $plaintext = json_encode([
            'pan' => $cardData['pan'],
            'pin' => $cardData['pin'],
            'cvv' => $cardData['cvv'],
            'expiryDate' => $cardData['expiryDate'],
        ], JSON_THROW_ON_ERROR);

        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $key = hash_pbkdf2('sha256', $secretKey, $salt, 310_000, 32, true);

        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        if ($ciphertext === false) {
            throw new RuntimeException('FCMB card data encryption failed.');
        }

        return base64_encode($salt . $iv . $ciphertext . $tag);
    }

    /**
     * A bank account for FCMB to settle funds into. Re-confirmed 2026-09-27
     * against card.md/transfer.md directly — card.md's table lists
     * settlements as Mandatory (initializeCard() now fails fast if unset,
     * rather than send a request FCMB will reject); transfer.md's is
     * Optional, and explicitly falls back to "the configured settlements
     * accounts" on FCMB's dashboard for this business id if omitted. That
     * fallback is the most likely explanation for a transaction that
     * reaches FCMB (the hash checks out, a session/virtual account gets
     * created) but never actually completes on ANY channel — if no
     * settlement account is configured on FCMB's dashboard either, there's
     * nowhere for the money to go. We don't have one yet (pending the
     * business's team lead) — omitted entirely until Settings (group
     * "fcmb", key "fcmb_settlement_account") is set, rather than guessing
     * a value into a live payment request. A single, full-payout account
     * once it exists (SPLIT/PERCENTAGE settlements across multiple
     * accounts is a real but separate feature this business hasn't asked
     * for).
     *
     * Payment routing (proposal, 2026-09-29) note: the new
     * settlement_accounts/split_rules system is NOT wired into this
     * method — Credo/FCMB's real subaccount-creation API shape couldn't
     * be confirmed against verified docs (see SubaccountProvisioningJob's
     * own docblock), so no settlement_account's subaccount_code is
     * actually live anywhere yet. This still reads the legacy
     * `fcmb_settlement_account` Setting exactly as before; a gateway row
     * created through the new system simply has no value here (the
     * catalog has no such credential field), so settlements() correctly
     * returns null for it — same "not configured yet" behavior, not a
     * regression.
     */
    private function settlements(): ?array
    {
        $accountNumber = $this->setting('fcmb_settlement_account');
        if (empty($accountNumber)) {
            return null;
        }

        return [[
            'accountNumber' => $accountNumber,
            'type' => 'FIXED',
            'category' => 'SINGLE',
        ]];
    }

    /**
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private function hostedRequest(string $method, string $path, ?array $params = null): array
    {
        $baseUrl = $this->setting('fcmb_base_url') ?? 'https://dev.clnx.io/api/v1/public';
        $businessId = $this->requireBusinessId();

        $request = Http::withHeaders(['x-business-id' => $businessId])->acceptJson();
        $url = rtrim($baseUrl, '/') . $path;

        $response = $method === 'get' ? $request->get($url) : $request->post($url, array_filter($params ?? [], static fn ($v) => $v !== null));

        return $this->decode($response, $method, $path);
    }

    /**
     * Bearer-authenticated, for the direct Card/Transfer/OTP family under
     * the non-"/public" base — see the class docblock.
     *
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private function directRequest(string $method, string $path, ?array $params = null): array
    {
        $businessId = $this->requireBusinessId();
        $token = $this->accessToken($businessId);

        $request = Http::withToken($token)->withHeaders(['x-business-id' => $businessId])->acceptJson();
        $url = rtrim($this->directBaseUrl(), '/') . $path;

        $response = $method === 'get' ? $request->get($url) : $request->post($url, array_filter($params ?? [], static fn ($v) => $v !== null));

        return $this->decode($response, $method, $path);
    }

    /**
     * api-token.md, confirmed 2026-09-11. The bearer token isn't static —
     * POST /user/auth/token with hash(requestReference|secretKey) mints a
     * JWT good for expiresIn seconds (documented as 3600). Cached for
     * 3300s (a 5-minute safety margin under the real expiry) so this
     * doesn't re-mint a fresh token on every single direct-API call.
     */
    private function accessToken(string $businessId): string
    {
        $secretKey = $this->requireSecretKey();
        $cacheKey = 'fcmb_access_token_' . md5($businessId . '|' . $secretKey);

        return Cache::remember($cacheKey, 3300, function () use ($businessId, $secretKey) {
            $requestReference = (string) Str::uuid();
            $hash = hash('sha512', "{$requestReference}|{$secretKey}");

            $response = Http::withHeaders(['x-business-id' => $businessId])->acceptJson()
                ->post(rtrim($this->directBaseUrl(), '/') . '/user/auth/token', [
                    'requestReference' => $requestReference,
                    'hash' => $hash,
                ]);

            $body = $this->decode($response, 'post', '/user/auth/token');
            $token = $body['data']['token'] ?? null;

            if (empty($token)) {
                throw new RuntimeException('FCMB token request did not return a token: ' . json_encode($body));
            }

            return $token;
        });
    }

    /** The direct API's base has no "/public" segment — derived from fcmb_base_url rather than a second setting, since both live under the same dashboard-configured host. */
    private function directBaseUrl(): string
    {
        $checkoutBase = $this->setting('fcmb_base_url') ?? 'https://dev.clnx.io/api/v1/public';

        return rtrim(preg_replace('#/public$#', '', $checkoutBase), '/');
    }

    private function decode($response, string $method, string $path): array
    {
        if ($response->failed()) {
            throw new RuntimeException("FCMB API call [{$method} {$path}] failed with HTTP {$response->status()}: " . $response->body());
        }

        $body = $response->json() ?? [];

        if (($body['status'] ?? null) === false) {
            throw new RuntimeException("FCMB API call [{$method} {$path}] returned an error: " . ($body['message'] ?? json_encode($body)));
        }

        return $body;
    }

    private function requireSecretKey(): string
    {
        $secretKey = $this->setting('fcmb_secret_key');
        if (empty($secretKey)) {
            throw new RuntimeException('FCMB is not configured — set fcmb_secret_key in Settings (group "fcmb").');
        }

        return $secretKey;
    }

    private function requireBusinessId(): string
    {
        $businessId = $this->setting('fcmb_business_id');
        if (empty($businessId)) {
            throw new RuntimeException('FCMB is not configured — set fcmb_business_id in Settings (group "fcmb").');
        }

        return $businessId;
    }

    /**
     * $key keeps its historical "fcmb_"-prefixed form at every call site
     * above; translated to the catalog's unprefixed field name when
     * reading a real gateway row. Note `fcmb_settlement_account` has no
     * matching catalog field (settlement_account/payment-routing's own
     * SettlementAccount system supersedes it, but isn't wired into this
     * client yet — see settlements()'s docblock) — looking it up against a
     * real gateway row correctly returns null, same as "not configured".
     */
    private function setting(string $key): ?string
    {
        if ($this->gateway !== null) {
            return $this->gateway->credentialValue(str_starts_with($key, 'fcmb_') ? substr($key, 5) : $key);
        }

        if ($this->settings === null) {
            $this->settings = Setting::query()->where('group', 'fcmb')->pluck('value', 'key')->all();
        }

        return $this->settings[$key] ?? null;
    }
}
