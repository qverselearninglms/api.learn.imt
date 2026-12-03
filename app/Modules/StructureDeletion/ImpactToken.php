<?php

namespace App\Modules\StructureDeletion;

use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Smart delete — the stateless `impactId` (API_CONTRACT.md endpoint 1):
 * an encrypted, MAC'd payload of subject type + id, issuing user, the
 * per-group counts (so a stale POST can name which keys changed), their
 * fingerprint, and an expiry TTL_MINUTES ahead.
 */
final class ImpactToken
{
    public const TTL_MINUTES = 15;

    /** @param array<string, int> $counts "bucket:key" => count @return array{impactId: string, expiresAt: string} */
    public static function issue(string $type, int $id, int $userId, array $counts): array
    {
        ksort($counts);
        $expiresAt = Carbon::now()->addMinutes(self::TTL_MINUTES)->utc();
        $token = Crypt::encryptString(json_encode([
            't' => $type,
            'i' => $id,
            'u' => $userId,
            'g' => $counts,
            'fp' => self::hash($counts),
            'exp' => $expiresAt->getTimestamp(),
        ], JSON_THROW_ON_ERROR));

        return ['impactId' => $token, 'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, int> the counts the token was issued for */
    public static function verify(string $token, string $type, int $id, int $userId): array
    {
        $expired = fn (string $why) => StructureDeletionException::make('IMPACT_EXPIRED', "This delete review is no longer valid ($why). Review the impact again.", ['reason' => $why], 409);

        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw $expired('unreadable');
        }

        if (! is_array($payload) || ($payload['t'] ?? null) !== $type || (int) ($payload['i'] ?? 0) !== $id) {
            throw $expired('issued for another record');
        }
        if ((int) ($payload['u'] ?? 0) !== $userId) {
            throw $expired('issued to another user');
        }
        if ((int) ($payload['exp'] ?? 0) < Carbon::now()->getTimestamp()) {
            throw $expired('expired');
        }
        $counts = is_array($payload['g'] ?? null) ? array_map('intval', $payload['g']) : [];
        if (! hash_equals(self::hash($counts), (string) ($payload['fp'] ?? ''))) {
            throw $expired('unreadable');
        }

        return $counts;
    }

    /** @param array<string, int> $then @param array<string, int> $now @return list<string> group keys whose bucket or count differ */
    public static function changedKeys(array $then, array $now): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($then), array_keys($now))) as $k) {
            if (($then[$k] ?? null) !== ($now[$k] ?? null)) {
                $changed[] = substr($k, strpos($k, ':') + 1);
            }
        }
        $changed = array_values(array_unique($changed));
        sort($changed);

        return $changed;
    }

    /** @param array<string, int> $counts */
    private static function hash(array $counts): string
    {
        ksort($counts);

        return hash('sha256', json_encode($counts, JSON_THROW_ON_ERROR));
    }
}
