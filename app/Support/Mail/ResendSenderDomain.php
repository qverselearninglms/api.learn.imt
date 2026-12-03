<?php

namespace App\Support\Mail;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resend refuses to send from a domain that is not verified on the account
 * ("The x.org domain is not verified"). MAIL_FROM_ADDRESS is a deploy secret
 * that is easy to get slightly wrong (odl.esut... vs odl-esut...), so instead
 * of trusting it we ask Resend - with the API key - which domains ARE
 * verified, and move the From address onto one of them, keeping its local
 * part (no-reply@...). With a correct key, mail goes out whatever domain the
 * env says.
 *
 * The verified list is cached (6h, 5 min after a failed lookup). A
 * "sending access only" key cannot list domains; then MAIL_VERIFIED_DOMAIN
 * is used if set, otherwise the address is left as it is.
 */
class ResendSenderDomain
{
    private const API = 'https://api.resend.com/domains';

    /** Rewrites $address onto a verified domain when its own domain is not verified. */
    public function resolve(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) {
            return $address;
        }
        $local = substr($address, 0, $at);
        $domain = strtolower(substr($address, $at + 1));

        $verified = $this->verifiedDomains();
        if ($verified === []) {
            $fallback = strtolower(trim((string) config('mail.verified_domain')));

            return $fallback !== '' && $fallback !== $domain ? "$local@$fallback" : $address;
        }
        if (in_array($domain, $verified, true)) {
            return $address;
        }

        return $local . '@' . $this->closest($domain, $verified);
    }

    /** @return list<string> lower-cased names of the account's verified domains */
    public function verifiedDomains(): array
    {
        $key = trim((string) (config('resend.api_key') ?: config('services.resend.key')));
        if ($key === '') {
            return [];
        }
        $cacheKey = 'resend:verified-domains:' . sha1($key);

        try {
            $cached = Cache::get($cacheKey);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached;
        }

        $domains = $this->fetch($key);

        try {
            Cache::put($cacheKey, $domains ?? [], $domains ? now()->addHours(6) : now()->addMinutes(5));
        } catch (Throwable) {
            // no cache available - we simply ask again next time
        }

        return $domains ?? [];
    }

    public function forget(): void
    {
        $key = trim((string) (config('resend.api_key') ?: config('services.resend.key')));
        try {
            Cache::forget('resend:verified-domains:' . sha1($key));
        } catch (Throwable) {
        }
    }

    /** @return list<string>|null null when the lookup failed */
    private function fetch(string $key): ?array
    {
        try {
            $response = Http::withToken($key)->acceptJson()->timeout(10)->get(self::API);
            if (! $response->successful()) {
                Log::warning('Resend: could not list domains (HTTP ' . $response->status() . '): ' . mb_substr($response->body(), 0, 300));

                return null;
            }
            $rows = $response->json('data');
            if (! is_array($rows)) {
                return null;
            }
            $names = [];
            foreach ($rows as $row) {
                if (is_array($row) && ($row['status'] ?? null) === 'verified' && is_string($row['name'] ?? null)) {
                    $names[] = strtolower($row['name']);
                }
            }

            return array_values(array_unique($names));
        } catch (Throwable $e) {
            Log::warning('Resend: could not list domains: ' . $e->getMessage());

            return null;
        }
    }

    /** The verified domain most like $domain: same letters ignoring dots/dashes, then a parent/child domain, then the first. */
    private function closest(string $domain, array $verified): string
    {
        $squash = fn (string $d) => preg_replace('/[^a-z0-9]/', '', $d);
        foreach ($verified as $v) {
            if ($squash($v) === $squash($domain)) {
                return $v;
            }
        }
        foreach ($verified as $v) {
            if (str_ends_with($domain, '.' . $v) || str_ends_with($v, '.' . $domain)) {
                return $v;
            }
        }
        $best = $verified[0];
        $bestScore = -1;
        foreach ($verified as $v) {
            similar_text($squash($v), $squash($domain), $pct);
            if ($pct > $bestScore) {
                [$best, $bestScore] = [$v, $pct];
            }
        }

        return $best;
    }
}
