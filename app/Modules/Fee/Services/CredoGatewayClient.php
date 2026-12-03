<?php

namespace App\Modules\Fee\Services;

use App\Models\Configuration\Setting;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin wrapper around Credo Central's REST checkout API, for the admission
 * payment flow's `/fees/payments/{application,acceptance,tuition}/initiate`
 * and `/fees/payments/verify/:reference` endpoints. Base URL / keys come
 * from the `settings` table (group "credo"), matching the pattern
 * MoodleApiClient already uses for Moodle base URL/token.
 *
 * CONFIRMED 2026-08-26 against real sandbox credentials + Credo's own docs
 * (docs.credocentral.com/docs/developers/authentication) — two things the
 * original "publicly documented REST shape" guess got wrong, both now
 * fixed here:
 *   1. No `Bearer ` prefix on the Authorization header — Credo passes the
 *      key directly. Sending `Bearer <key>` made Credo's own auth layer
 *      try to decode the whole "Bearer <key>" string as a JWT and reject
 *      it with a "Malformed token" 401 (visible only in the response's
 *      Www-Authenticate header, not its body — our own error message
 *      only logged the empty body, which is why this took a live probe
 *      to actually see).
 *   2. POST /transaction/initialize authenticates with the PUBLIC key,
 *      not the secret key — the secret key is for server-side-only calls
 *      (verify/query a transaction). Using the secret key on initialize
 *      is a second, independent reason that call would fail even with
 *      the Bearer prefix fixed.
 *   3. Amounts are in kobo (NGN's minor unit, ×100), not naira — every
 *      other amount in this app's domain (Invoice/Payment) is naira, so
 *      the ×100/÷100 conversion happens only at this gateway boundary,
 *      not anywhere else. Missing this wouldn't just fail loudly like
 *      #1/#2 did — a real payment would go through Credo at 1/100th of
 *      the intended amount, silently.
 *   4. CONFIRMED 2026-08-27 — GET /transaction/verify/{reference} is the
 *      wrong path shape entirely; Credo's real path is
 *      GET /transaction/{reference}/verify (reference in the middle, not
 *      after "verify"). The wrong path 401'd with the exact same
 *      "Full authentication is required" message an auth failure would
 *      give, which is why this took a docs lookup rather than a live
 *      probe to catch — every header/key/method combination against the
 *      wrong path failed identically.
 *   5. CONFIRMED 2026-08-27 against a real settled transaction (once #4
 *      above stopped masking it) — Credo signals success via a numeric
 *      data.status result code (0 = success), not the word "success", and
 *      the settled amount is data.transAmount, not data.amount.
 *   6. CONFIRMED 2026-08-27 against a real payment (PAY-2026-000003) that
 *      landed on Credo's own generic receipt page instead of redirecting
 *      anywhere — initializeCheckout() was sending the field as
 *      `callbackurl` (all lowercase); Credo's real (required) field name
 *      is `callbackUrl` (camelCase). An unrecognized key is silently
 *      dropped rather than rejected, so this failed silently with a 200
 *      OK and a real checkout URL — nothing about the initialize response
 *      itself hinted at the problem, only the missing redirect afterward.
 */
class CredoGatewayClient implements PaymentGatewayContract
{
    private ?array $settings = null;

    /**
     * Payment routing (proposal, 2026-09-29) §1 — credentials now live on a
     * specific `payment_gateways` row (several rows can share provider
     * "credo" with different keys), not one global Settings group.
     * PaymentGatewayResolver::resolveGateway() always constructs this with
     * a real row once any exist; $gateway stays null only as the
     * transitional fallback for an environment where the payment-routing
     * migration (2026_10_01_000007) hasn't run yet, in which case
     * setting() below reads the old Settings group exactly as before —
     * nothing breaks pre-migration, and behavior converges automatically
     * once it has, since the migration copies today's exact values into
     * the new row.
     */
    public function __construct(private readonly ?\App\Models\Payment\PaymentGateway $gateway = null)
    {
    }

    /**
     * @return array{authorizeUrl: string, reference: string}
     */
    /**
     * $payType is ignored — Credo has no equivalent channel-restriction concept.
     *
     * $splitConfiguration — payment routing (proposal, 2026-09-29) §7.
     * Credo's real field, confirmed 2026-10-01 against
     * docs.credocentral.com/docs/settlement/dynamic ("Dynamic Split
     * Settlement Configuration", with a full worked example) — NOT yet
     * confirmed against a live sandbox call the way every other field on
     * this endpoint was (see this class's own docblock for how many
     * rounds that took historically, e.g. the callbackUrl casing bug).
     * Each entry: `{accountId: string, splitType: 0|1, splitValue: number,
     * isDefault: 0|1}` — accountId is the destination's bank code +
     * account number concatenated with NO separator (e.g. "044" +
     * "1234567890" = "0441234567890"); splitType 0 = percentage,
     * 1 = flat; splitValue is a percentage (0-100) or a flat amount in
     * kobo; isDefault marks the one entry that absorbs the remainder.
     * Per that same page, Credo also requires "dynamic split settlement"
     * to be enabled by their support team on the merchant account before
     * this has any effect — recommend a real sandbox test before relying
     * on this in production. SplitRuleService::buildSnapshot() already
     * builds entries in exactly this shape for a Credo gateway.
     */
    public function initializeCheckout(float $amount, string $reference, string $email, ?string $callbackUrl, string $firstName = '', string $lastName = '', ?string $payType = null, ?array $splitConfiguration = null, ?array $details = null): array
    {
        // 2026-11-25: Credo's dashboard showed no Service ID and no payer
        // name for any portal payment: only amount/email/reference were sent.
        // Now also serviceCode (the fee type's own, else this gateway's
        // default), the payer's name and phone, and metadata.customFields.
        $serviceCode = $this->serviceCodeFor($details);
        $base = [
            'amount' => (int) round($amount * 100),
            'email' => $email,
            'reference' => $reference,
            'callbackUrl' => $callbackUrl,
            'splitConfiguration' => $splitConfiguration,
        ];
        $extra = array_filter([
            'customerFirstName' => trim($firstName) !== '' ? trim($firstName) : null,
            'customerLastName' => trim($lastName) !== '' ? trim($lastName) : null,
            'customerPhoneNumber' => ($details['phone'] ?? null) ?: null,
            'serviceCode' => $serviceCode,
            'metadata' => ($details['metadata'] ?? []) !== [] ? ['customFields' => array_map(fn ($f) => [
                'variable_name' => \Illuminate\Support\Str::snake((string) $f['name']),
                'value' => (string) $f['value'],
                'display_name' => (string) $f['name'],
            ], $details['metadata'])] : null,
        ], fn ($v) => $v !== null);

        try {
            // request() already array_filter()s this (drops null callbackUrl/splitConfiguration), same as every other call site in this class.
            $response = $this->request('post', '/transaction/initialize', 'credo_public_key', $base + $extra);
        } catch (GatewayHttpException $e) {
            // Never block a payment over the extras: a Service ID or field Credo
            // refuses (4xx) is logged and the payment starts without them.
            if ($extra === [] || $e->status < 400 || $e->status >= 500 || $e->isAuthFailure()) {
                throw $e;
            }
            \Illuminate\Support\Facades\Log::channel('payments')->warning('Credo refused the service code or payer details; payment started without them', ['reference' => $reference, 'serviceCode' => $serviceCode, 'error' => $e->getMessage()]);
            $serviceCode = null;
            $response = $this->request('post', '/transaction/initialize', 'credo_public_key', $base);
        }
        $this->lastServiceCode = $serviceCode;

        $data = $response['data'] ?? [];
        // A 200 without a checkout link left the payer with a PENDING
        // attempt and nothing to pay with (2026-11-16): fail loudly instead.
        if (empty($data['authorizationUrl']) || ! str_starts_with(strtolower((string) $data['authorizationUrl']), 'https://')) {
            throw new GatewayHttpException('Credo did not return a secure checkout link: ' . mb_substr(json_encode($response) ?: '', 0, 500), 502, is_string($response['message'] ?? null) ? $response['message'] : null);
        }

        return [
            'authorizeUrl' => $data['authorizationUrl'] ?? '',
            // Credo's `reference` is our business reference. Verification
            // requires Credo's own transaction reference (`credoReference`,
            // also returned as `transRef` by some API versions).
            'reference' => $data['credoReference'] ?? $data['transRef'] ?? $data['reference'] ?? $reference,
        ];
    }

    /**
     * Credo's verify `data.status`: 0 is the only documented success code.
     * Hardened 2026-10-10 — any other code used to be read as "failed", so a
     * payer who came back before Credo had settled (or an in-progress
     * transfer) was marked FAILED. Now a non-zero code is only "failed" when
     * Credo's own message says so; anything else is "pending" and re-checked
     * by the webhook / reconcile job until it settles or expires.
     */
    private const FAILURE_MESSAGE = '/fail|declin|cancel|reject|revers|insufficient|expired|invalid|abandon|not\s+successful|unsuccessful/i';

    /**
     * @return array{status: 'success'|'failed'|'pending', amount: float|null, currency: string|null, businessRef: string|null, gatewayResponse: array}
     */
    public function verifyTransaction(string $reference, ?string $method = null): array
    {
        // $method: part of the shared PaymentGatewayContract (FCMB uses it
        // to pick between two different verify endpoints) - Credo only
        // ever has one, so it's accepted and ignored here.
        $response = $this->request('get', '/transaction/' . rawurlencode($reference) . '/verify', 'credo_secret_key');

        // CONFIRMED 2026-08-27 against a real settled transaction — data.status
        // is a numeric result code (0 = success, e.g. paired with
        // statusMessage "Successfully processed"), not the word "success" as
        // originally guessed; the field carrying the settled amount is
        // transAmount, not amount.
        $data = $response['data'] ?? [];
        $settledAmount = $data['transAmount'] ?? $data['amount'] ?? null;
        $message = (string) ($data['statusMessage'] ?? $data['message'] ?? '');

        $status = match (true) {
            isset($data['status']) && (int) $data['status'] === 0 => 'success',
            preg_match(self::FAILURE_MESSAGE, $message) === 1 => 'failed',
            default => 'pending',
        };

        return [
            'status' => $status,
            // Naira, not kobo (2026-11-18): a live ₦100 fee paid with ₦101.50
            // came back as transAmount 100 - dividing by 100 made it ₦1 and
            // held every real payment for review as AMOUNT_MISMATCH. Only
            // initialize takes kobo.
            'amount' => $settledAmount !== null ? (float) $settledAmount : null,
            'currency' => isset($data['currencyCode']) ? strtoupper((string) $data['currencyCode']) : (isset($data['currency']) ? strtoupper((string) $data['currency']) : null),
            'businessRef' => $data['businessRef'] ?? null,
            // Credo's own result code and wording, kept on the payment so the payer sees why (2026-10-27).
            'code' => isset($data['status']) ? (string) $data['status'] : null,
            'message' => $message !== '' ? $message : null,
            'gatewayResponse' => $data,
        ];
    }

    /**
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, string $keySettingName, ?array $params = null): array
    {
        $baseUrl = $this->setting('credo_base_url') ?? 'https://api.credocentral.com';
        $key = $this->setting($keySettingName);

        if (empty($key)) {
            throw new RuntimeException("Credo is not configured — set {$keySettingName} (and optionally credo_base_url) in Settings (group \"credo\").");
        }

        // No "Bearer " prefix — Credo expects the raw key as the header value.
        // Explicit timeouts (2026-11-16): a hung Credo call must not hold the
        // invoice row lock or a PHP worker for Laravel's default 30 s.
        // Every header spelled out, with our own User-Agent (2026-11-18): the
        // default "GuzzleHttp/7" may be blocked by Cloudflare in front of
        // Credo when it comes from a datacenter IP (162.254.34.35 got
        // 403 "Access denied" while the same keys worked from a PC).
        $request = Http::withHeaders([
            'Authorization' => trim($key),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'User-Agent' => 'ESUT-ODL-Portal/1.0 (+' . rtrim((string) config('app.url'), '/') . ')',
        ])->asJson()->connectTimeout(5)->timeout(20);
        $url = rtrim($baseUrl, '/') . $path;
        if (! str_starts_with(strtolower($url), 'https://') && app()->environment('production')) {
            throw new RuntimeException('Credo base URL must use https.');
        }

        // Only the read (verify) is retried, on a dropped connection or a 5xx:
        // it changes nothing at Credo. Initialize is not retried here; a
        // client retry comes back through the Idempotency-Key and the
        // open-attempt reuse in PaymentService instead.
        if ($method === 'get') {
            $request = $request->retry(3, 300, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException
                || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->serverError()), throw: false);
        }

        try {
            $response = $method === 'get' ? $request->get($url) : $request->post($url, array_filter($params ?? []));
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new GatewayHttpException("Credo API call [{$method} {$path}] could not connect: " . $e->getMessage(), 504, null);
        }

        if ($response->failed()) {
            $wwwAuthenticate = $response->header('Www-Authenticate');
            $detail = $response->body() !== '' ? $response->body() : ($wwwAuthenticate ?: '(empty body)');
            $gatewayMessage = $response->json('message') ?? $response->json('error');
            throw new GatewayHttpException(
                "Credo API call [{$method} {$path}] failed with HTTP {$response->status()}: {$detail}",
                $response->status(),
                is_string($gatewayMessage) ? $gatewayMessage : null,
            );
        }

        return $response->json() ?? [];
    }

    /** The Service ID the last initializeCheckout() was sent with (null = none), for the payment record. */
    public ?string $lastServiceCode = null;

    /** The fee type's own Service ID, else this gateway's default (setting service_code). */
    private function serviceCodeFor(?array $details): ?string
    {
        $code = trim((string) ($details['serviceCode'] ?? ''));
        if ($code === '') {
            $code = trim((string) $this->setting('credo_service_code'));
        }

        return $code !== '' ? $code : null;
    }

    /** $key keeps its historical "credo_"-prefixed form at every call site above; translated to the catalog's unprefixed field name when reading a real gateway row. */
    private function setting(string $key): ?string
    {
        if ($this->gateway !== null) {
            return $this->gateway->credentialValue(str_starts_with($key, 'credo_') ? substr($key, 6) : $key);
        }

        if ($this->settings === null) {
            $this->settings = Setting::query()->where('group', 'credo')->pluck('value', 'key')->all();
        }

        return $this->settings[$key] ?? null;
    }
}
