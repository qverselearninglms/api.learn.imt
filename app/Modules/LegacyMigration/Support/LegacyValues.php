<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Str;

/** Turns the old portal's loosely-typed values into what this app stores. */
final class LegacyValues
{
    /** "2025-2026", "2025/2026", "2025_26", " 2025 / 2026 " -> "2025/2026". Null if not a session. */
    public static function session(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        // Mangled values such as "2025/2F2026" (a URL-encoded slash, %2F,
        // half-decoded): two consecutive four-digit years are enough.
        $value = rawurldecode($value);
        if (preg_match_all('/20\d{2}/', $value, $years) && count($years[0]) >= 2
            && (int) $years[0][1] === (int) $years[0][0] + 1) {
            return $years[0][0] . '/' . $years[0][1];
        }
        if (! preg_match('/(20\d{2})\s*[-\/_ ]\s*(20)?(\d{2})/', $value, $m)) {
            return null;
        }
        $start = (int) $m[1];
        $end = (int) ('20' . $m[3]);
        if ($end !== $start + 1) {
            return null;
        }

        return $start . '/' . $end;
    }

    /** "100", "100L", "100 Level", "Level 100", "1" -> 100. Null if unknown. */
    public static function level(string|int|null $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! preg_match('/(\d{1,3})/', (string) $value, $m)) {
            return null;
        }
        $n = (int) $m[1];
        if ($n >= 1 && $n <= 9) {
            $n *= 100;
        }

        return ($n >= 100 && $n <= 900 && $n % 100 === 0) ? $n : null;
    }

    /** "1", "First", "1st Semester" -> 1; "2", "Second" -> 2. */
    public static function semester(string|int|null $value): ?int
    {
        $v = Str::lower(trim((string) $value));
        if ($v === '') {
            return null;
        }
        // The old portal also wrote "1SM" / "2SM" (2026-11-29), and some
        // values use _ or - between words.
        if (preg_match('/^([12])\s*(sm|sem|semester)\b/', $v, $m)) {
            return (int) $m[1];
        }
        $v = preg_replace('/[_\-]+/', ' ', $v);
        if (preg_match('/\b(1|1st|first|one)\b/', $v)) {
            return 1;
        }
        if (preg_match('/\b(2|2nd|second|two)\b/', $v)) {
            return 2;
        }

        return null;
    }

    public static function semesterName(int $number): string
    {
        return $number === 1 ? 'First Semester' : 'Second Semester';
    }

    public static function gender(?string $value): ?string
    {
        $v = Str::lower(trim((string) $value));

        return match (true) {
            in_array($v, ['m', 'male', 'man', 'boy'], true) => 'MALE',
            in_array($v, ['f', 'female', 'woman', 'girl'], true) => 'FEMALE',
            default => null,
        };
    }

    public static function email(?string $value): ?string
    {
        $v = Str::lower(trim((string) $value));

        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
    }

    public static function phone(?string $value): ?string
    {
        // "0803..., 0806..." / "0803... or 0806...": keep the first number
        // rather than gluing two together.
        $first = preg_split('/[\/,;|]|\bor\b/i', (string) $value)[0] ?? '';
        $v = preg_replace('/[^\d+]/', '', $first);
        if ($v === '') {
            $v = preg_replace('/[^\d+]/', '', (string) $value);
        }

        return $v === '' ? null : mb_substr($v, 0, 30);
    }

    public static function text(?string $value, int $max): ?string
    {
        $v = trim((string) $value);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** A bcrypt hash Laravel's Hash::check() can verify as-is. */
    public static function isBcrypt(?string $hash): bool
    {
        return is_string($hash) && preg_match('/^\$2[aby]\$\d{2}\$.{53}$/', $hash) === 1;
    }

    /** Old program value ("DEGREE", "PGD", "M.Sc Education", ...) -> a key of config('legacy_migration.program_types'). */
    public static function programType(?string $value): string
    {
        $v = Str::upper(preg_replace('/[^A-Za-z]/', '', (string) $value));
        $types = array_keys(config('legacy_migration.program_types'));

        foreach ($types as $type) {
            if ($v === $type) {
                return $type;
            }
        }

        return match (true) {
            str_contains($v, 'PHD') => 'PHD',
            str_contains($v, 'PGD') || str_contains($v, 'POSTGRADUATEDIPLOMA') => 'PGD',
            str_starts_with($v, 'MSC') || str_starts_with($v, 'MA') || str_starts_with($v, 'MED') || str_contains($v, 'MASTER') => 'MSC',
            default => (string) config('legacy_migration.default_program_type', 'DEGREE'),
        };
    }

    /** An uppercase code of at most $max chars from a name ("Computer Science" -> "CS"). */
    public static function codeFrom(?string $name, int $max): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', (string) $name, -1, PREG_SPLIT_NO_EMPTY) ?: ['X'];
        $stop = ['OF', 'AND', 'THE', 'FOR', 'IN'];
        $initials = '';
        foreach ($words as $w) {
            if (! in_array(Str::upper($w), $stop, true)) {
                $initials .= Str::upper($w[0]);
            }
        }
        if (strlen($initials) < 2) {
            $initials = Str::upper(substr(implode('', $words), 0, 4));
        }

        return substr($initials, 0, $max);
    }

    /** A plausible past date as "Y-m-d H:i:s", or null ("0000-00-00", garbage, future). */
    public static function date(?string $value): ?string
    {
        $v = trim((string) $value);
        if ($v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            return null;
        }
        $year = (int) date('Y', $ts);

        return ($year >= 1900 && $year <= (int) date('Y')) ? date('Y-m-d H:i:s', $ts) : null;
    }
}
