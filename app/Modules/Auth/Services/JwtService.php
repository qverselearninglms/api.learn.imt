<?php

namespace App\Modules\Auth\Services;

use RuntimeException;

/**
 * Minimal dependency-free HS256 JWT encode/decode. No external package
 * (firebase/php-jwt etc.) is installed — this environment has no network
 * access for `composer require` — so this hand-rolls the JWT algebra
 * per RFC 7519 for the HS256 case only, which is all auth_workflow.md needs.
 */
class JwtService
{
    private readonly string $secret;

    public function __construct()
    {
        $key = (string) config('app.key');
        $this->secret = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;

        if ($this->secret === '') {
            throw new RuntimeException('APP_KEY is not set; cannot sign JWTs.');
        }
    }

    /**
     * @param array<string, mixed> $claims Payload claims excluding iat/exp, which are added here.
     */
    public function encode(array $claims, int $ttlSeconds): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $now = time();
        $payload = [...$claims, 'iat' => $now, 'exp' => $now + $ttlSeconds];

        $segments = [
            self::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)),
            self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];

        $signature = hash_hmac('sha256', implode('.', $segments), $this->secret, true);
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    /**
     * @return array<string, mixed> The decoded payload claims.
     *
     * @throws RuntimeException if the token is malformed, has an invalid signature, or has expired.
     */
    public function decode(string $token): array
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed token.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $expectedSignature = hash_hmac(
            'sha256',
            "{$encodedHeader}.{$encodedPayload}",
            $this->secret,
            true
        );

        if (!hash_equals($expectedSignature, self::base64UrlDecode($encodedSignature))) {
            throw new RuntimeException('Invalid token signature.');
        }

        $payload = json_decode(self::base64UrlDecode($encodedPayload), true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($payload) || !isset($payload['exp']) || time() >= (int) $payload['exp']) {
            throw new RuntimeException('Token has expired.');
        }

        return $payload;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
