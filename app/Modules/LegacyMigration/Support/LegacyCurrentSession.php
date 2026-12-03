<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Which session the old portal is running now, named the new app's way
 * ("2026/2027"). Every step that needs "the current session" asks this.
 *
 * 1. LEGACY_CURRENT_SESSION, when set, is an explicit override.
 * 2. Otherwise the old academic_sessions row flagged active (status,
 *    is_active, is_current, active or current column).
 * 3. Otherwise the newest session in the old academic_sessions table.
 *
 * Before 2026-11-12 the config defaulted to "2025/2026" and the old table was
 * never read, so a copy whose active session was 2026/2027 was still treated
 * as 2025/2026.
 */
final class LegacyCurrentSession
{
    public const FLAG_COLUMNS = ['status', 'is_active', 'is_current', 'active', 'current'];

    private const TRUE_VALUES = ['1', 'true', 'yes', 'on', 'active', 'current', 'open', 'opened', 'running'];

    /** @return array{0: ?string, 1: string} [session, where it came from] */
    public static function resolve(ConnectionInterface $legacy, mixed $override): array
    {
        if (($s = LegacyValues::session(is_string($override) ? $override : null)) !== null) {
            return [$s, 'from the LEGACY_CURRENT_SESSION setting'];
        }

        [$session, $source] = self::fromLegacy($legacy);
        if (self::invalidOverride($override)) {
            $source .= '; LEGACY_CURRENT_SESSION="' . $override . '" was ignored because it is not a session like 2026/2027';
        }

        return [$session, $source];
    }

    /** True when LEGACY_CURRENT_SESSION is set but is not a session name. */
    public static function invalidOverride(mixed $override): bool
    {
        return is_string($override) && trim($override) !== '' && LegacyValues::session($override) === null;
    }

    /** @return array{0: ?string, 1: string} */
    private static function fromLegacy(ConnectionInterface $legacy): array
    {
        try {
            $schema = $legacy->getSchemaBuilder();
            if (! $schema->hasTable('academic_sessions') || ! $schema->hasColumn('academic_sessions', 'name')) {
                return [null, 'not found: the old database has no academic_sessions table'];
            }
            $flags = array_values(array_filter(self::FLAG_COLUMNS, fn ($c) => $schema->hasColumn('academic_sessions', $c)));
            $rows = $legacy->table('academic_sessions')->get(['name', ...$flags])->map(fn ($r) => (array) $r)->all();
        } catch (Throwable $e) {
            return [null, 'not found: ' . $e->getMessage()];
        }

        return self::pick($rows);
    }

    /**
     * @param array<int, array<string, mixed>> $rows Old academic_sessions rows (name + any flag columns).
     * @return array{0: ?string, 1: string}
     */
    public static function pick(array $rows): array
    {
        $active = [];
        $all = [];
        foreach ($rows as $row) {
            $name = LegacyValues::session(isset($row['name']) ? (string) $row['name'] : null);
            if ($name === null) {
                continue;
            }
            $all[] = $name;
            foreach (self::FLAG_COLUMNS as $col) {
                if (array_key_exists($col, $row) && self::isTrue($row[$col])) {
                    $active[] = $name;
                    break;
                }
            }
        }

        $active = array_values(array_unique($active));
        rsort($active);
        if (count($active) === 1) {
            return [$active[0], "the old portal's active session (academic_sessions)"];
        }
        if (count($active) > 1) {
            return [$active[0], 'the newest of the sessions the old portal marks active (' . implode(', ', $active) . ')'];
        }
        if ($all !== []) {
            rsort($all);

            return [$all[0], 'the newest session in the old academic_sessions table (none is marked active)'];
        }

        return [null, 'not found: the old academic_sessions table has no sessions'];
    }

    private static function isTrue(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $v > 0;
        }

        return is_string($v) && in_array(strtolower(trim($v)), self::TRUE_VALUES, true);
    }
}
