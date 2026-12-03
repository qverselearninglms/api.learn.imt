<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\PaymentGateway;
use App\Models\User;
use App\Modules\Fee\Contracts\PaymentGatewayContract;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * TransactPay hosted checkout (2026-10-14). Ported from the team's working
 * integration in the CDP UNIZIK portal (app/Services/Payments/
 * TransactPayGateway.php — exercised against the live API), adapted to this
 * app's PaymentGatewayContract so TransactPay runs through the same pipeline
 * as Credo: Idempotency-Key + attempt reuse on initiate, the webhook inbox,
 * re-verification of every webhook, and the compare-then-write reconcile job.
 *
 * API (base https://payment-api-service.transactpay.ai — one host for test
 * and live; the key decides: PGW-PUBLICKEY-TEST-… is test mode):
 *  - Create:  POST /payment/create, header api-key: PUBLIC key, body
 *             {"data": base64(RSA-PKCS#1 v1.5(json))} → {isSuccess, redirectUrl, message}.
 *  - Verify:  POST /payment/order/verify, header api-key: SECRET key, plain
 *             body {"reference"} → {statusCode "00", data {statusId, status,
 *             orderReference, orderAmount, totalAmountCharged, customerFee,
 *             paymentReference, paymentMethod, paymentResponseMessage, …}}.
 * Status ids: 1 Initiated, 2 Pending, 3 Awaiting-Confirmation, 7 Processing
 * (may still succeed) · 5 Successful · 4 Failed · 6 Reversed.
 *
 * The order reference IS our payment reference_number, so a verify always
 * looks up exactly our attempt, and a webhook maps straight back to it.
 */
class TransactPayGatewayClient implements PaymentGatewayContract
{
    public const DEFAULT_BASE_URL = 'https://payment-api-service.transactpay.ai';

    private const CREATE_PATH = '/payment/create';
    private const VERIFY_PATH = '/payment/order/verify';

    private const STATUS_FAILED = 4;
    private const STATUS_SUCCESSFUL = 5;
    private const STATUS_REVERSED = 6;
    /** Initiated, Pending, Awaiting-Confirmation, Processing — may still succeed (e.g. a transfer clearing). */
    private const STATUS_PENDING = [1, 2, 3, 7];

    public function __construct(private readonly PaymentGateway $gateway)
    {
    }

    /** Test keys look like PGW-PUBLICKEY-TEST-… / PGW-SECRETKEY-TEST-…; no real money moves. */
    public static function isTestKey(?string $key): bool
    {
        return str_contains(strtoupper((string) $key), '-TEST-');
    }

    /**
     * $payType / $splitConfiguration: TransactPay's hosted page offers its own
     * channels and has no split settlement — both ignored.
     */
    public function initializeCheckout(float $amount, string $reference, string $email, ?string $callbackUrl, string $firstName = '', string $lastName = '', ?string $payType = null, ?array $splitConfiguration = null, ?array $details = null): array
    {
        $payload = [
            'customer' => [
                'firstname' => Str::limit($firstName, 40, ''),
                'lastname' => Str::limit($lastName, 40, ''),
                'mobile' => (string) (User::query()->where('email', $email)->value('phone_number') ?? ''),
                'country' => 'NG',
                'email' => $email,
            ],
            'order' => [
                // Naira, at most 2 decimals — TransactPay rejects kobo and e.g. 100.555.
                'amount' => round($amount, 2),
                'reference' => $reference,
                'description' => 'Payment ' . $reference,
                'currency' => 'NGN',
            ],
            // Our callback is path-based (/payments/callback/{reference}), so
            // TransactPay appending "?order_payment_reference=…" can't corrupt it.
            'payment' => ['RedirectUrl' => (string) $callbackUrl],
        ];

        $response = $this->post(self::CREATE_PATH, $this->credential('public_key'), [
            'data' => self::encrypt(json_encode($payload, JSON_UNESCAPED_SLASHES), (string) $this->credential('encryption_key')),
        ]);
        $body = $response->json() ?? [];

        if (! $response->successful() || ! ($body['isSuccess'] ?? false) || empty($body['redirectUrl'])) {
            $message = (string) ($body['message'] ?? 'Unable to start the payment with TransactPay.');
            throw new GatewayHttpException("TransactPay create order failed (HTTP {$response->status()}): {$message}", $response->status(), $message);
        }

        return ['authorizeUrl' => (string) $body['redirectUrl'], 'reference' => $reference];
    }

    /**
     * $reference is our order reference. Returns the contract's shape:
     * status success | failed | pending | reversed (reversed only ever for a
     * TransactPay statusId 6 — PaymentService treats it as a reversal of a
     * COMPLETED payment and as a failure of anything else).
     */
    public function verifyTransaction(string $reference, ?string $method = null): array
    {
        $response = $this->post(self::VERIFY_PATH, $this->credential('secret_key'), ['reference' => $reference], retry: true);
        $body = $response->json() ?? [];
        $bodyCode = (string) ($body['statusCode'] ?? '');

        // A bad key, rate limit or outage says nothing about the payment
        // itself: a gateway error (never "failed"), so nothing is downgraded.
        if (! $response->successful() || in_array($bodyCode, ['401', '403'], true)) {
            $status = in_array($bodyCode, ['401', '403'], true) ? (int) $bodyCode : $response->status();
            $message = (string) ($body['message'] ?? $body['error']['message'] ?? 'unknown error');
            throw new GatewayHttpException("TransactPay verify failed (HTTP {$status}): {$message}", $status, $message);
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $statusId = (int) ($data['statusId'] ?? 0);
        $orderReference = (string) ($data['orderReference'] ?? '');
        $ownOrder = $orderReference === $reference;

        $status = match (true) {
            ! $ownOrder => 'pending', // not (yet) our order — never settle on someone else's data
            $bodyCode === '00' && $statusId === self::STATUS_SUCCESSFUL => 'success',
            $statusId === self::STATUS_REVERSED => 'reversed',
            $statusId === self::STATUS_FAILED => 'failed',
            in_array($statusId, self::STATUS_PENDING, true) => 'pending',
            default => 'pending',
        };

        // orderAmount is what we asked for; totalAmountCharged also includes
        // any fee passed on to the payer, so strip that if orderAmount is absent.
        // The card/transfer attempt carries the processor's own answer (e.g.
        // PG04 "card was declined"); the order level repeats it once settled.
        $attempt = is_array($data['orderPayments'] ?? null) && $data['orderPayments'] !== [] ? end($data['orderPayments']) : [];

        $amount = $data['orderAmount'] ?? (isset($data['totalAmountCharged']) ? (float) $data['totalAmountCharged'] - (float) ($data['customerFee'] ?? 0) : null);

        return [
            'status' => $status,
            'amount' => $amount !== null ? (float) $amount : null,
            'currency' => isset($data['currency']) ? strtoupper((string) $data['currency']) : null,
            'businessRef' => $orderReference !== '' ? $orderReference : null,
            // Never overwrite gateway_transaction_id: verify must keep using our order reference.
            'transactionId' => null,
            'code' => $data['paymentResponseCode'] ?? $attempt['responseCode'] ?? null,
            'message' => $data['paymentResponseMessage'] ?? $attempt['responseMessage'] ?? $data['status'] ?? null,
            'gatewayResponse' => $data,
        ];
    }

    public function isTestMode(): bool
    {
        return self::isTestKey($this->credential('public_key')) || self::isTestKey($this->credential('secret_key'));
    }

    /**
     * RSA PKCS#1 v1.5 encrypt $plaintext with a TransactPay encryption key,
     * base64 encoded. The dashboard key is
     * base64("4096!<RSAKeyValue><Modulus>…</Modulus><Exponent>…</Exponent></RSAKeyValue>").
     * openssl pads with random bytes (the spec), unlike some community SDKs.
     */
    public static function encrypt(string $plaintext, string $encryptionKey): string
    {
        $decoded = base64_decode(trim($encryptionKey), true);
        if ($decoded === false || ! str_contains($decoded, '<RSAKeyValue>')) {
            throw new RuntimeException('TransactPay encryption key is missing or malformed — paste it exactly as shown on the TransactPay dashboard (API Keys & Webhooks).');
        }
        $xml = substr($decoded, strpos($decoded, '<RSAKeyValue>'));
        if (! preg_match('#<Modulus>([^<]+)</Modulus>#', $xml, $m) || ! preg_match('#<Exponent>([^<]+)</Exponent>#', $xml, $e)) {
            throw new RuntimeException('TransactPay encryption key is missing its Modulus/Exponent.');
        }

        $modulus = base64_decode($m[1]);
        // PKCS#1 v1.5 fits at most (key size - 11) bytes in one block.
        $maxBytes = strlen(ltrim($modulus, "\x00")) - 11;
        if (strlen($plaintext) > $maxBytes) {
            throw new RuntimeException('TransactPay payload is too large to encrypt (' . strlen($plaintext) . " > {$maxBytes} bytes).");
        }

        while (openssl_error_string() !== false) {
            // clear stale errors so the message below is accurate
        }
        if (! openssl_public_encrypt($plaintext, $encrypted, self::rsaPublicKeyPem($modulus, base64_decode($e[1])), OPENSSL_PKCS1_PADDING)) {
            throw new RuntimeException('TransactPay payload encryption failed: ' . openssl_error_string());
        }

        return base64_encode($encrypted);
    }

    /** SubjectPublicKeyInfo PEM from raw big-endian modulus/exponent bytes. */
    private static function rsaPublicKeyPem(string $modulus, string $exponent): string
    {
        $rsaPublicKey = self::derSequence(self::derInteger($modulus) . self::derInteger($exponent));
        // AlgorithmIdentifier: rsaEncryption (1.2.840.113549.1.1.1) + NULL params
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $spki = self::derSequence($algorithm . "\x03" . self::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) > 0x7F) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::derLength(strlen($bytes)) . $bytes;
    }

    private static function derSequence(string $content): string
    {
        return "\x30" . self::derLength(strlen($content)) . $content;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /** Verify is read-only, so it retries rate limits (429) and server errors (5xx); create never retries (it would start a second order). */
    private function post(string $path, ?string $apiKey, array $body, bool $retry = false): HttpResponse
    {
        if (empty($apiKey)) {
            throw new RuntimeException('TransactPay is not configured — set its keys on the Payment Gateways screen.');
        }

        $request = Http::timeout(30)->acceptJson()->withHeaders(['api-key' => $apiKey]);
        if ($retry) {
            $request->retry(3, fn (int $attempt) => $attempt * 500, function ($exception) {
                return $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && in_array($exception->response->status(), [429, 500, 502, 503, 504], true));
            }, throw: false);
        }

        $baseUrl = $this->credential('base_url') ?: self::DEFAULT_BASE_URL;
        try {
            return $request->post(rtrim($baseUrl, '/') . $path, $body);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Unable to reach TransactPay: ' . $e->getMessage(), 0, $e);
        }
    }

    private function credential(string $field): ?string
    {
        return $this->gateway->credentialValue($field);
    }
}
