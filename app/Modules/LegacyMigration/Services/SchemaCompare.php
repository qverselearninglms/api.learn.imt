<?php

namespace App\Modules\LegacyMigration\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Old database structure vs this app, column by column
 * (config/legacy_schema_map.php says where each old column goes).
 *
 * Reads information_schema of BOTH databases, then for every old column:
 *   - is it in the map?                         (UNMAPPED_COLUMN / UNMAPPED_TABLE)
 *   - does each "table.column" target exist?    (MISSING_TARGET)
 *   - for text targets: is any REAL old value longer than the target column?
 *     (DATA_TOO_LONG - those values would be cut; the archive still has them)
 *   - number targets: old decimals with more digits than the target (PRECISION_RISK)
 *
 * Used by GET /system/legacy-migration/schema-compare (super admin
 * "Structure" screen) and by the preflight step. Read-only on both sides.
 */
class SchemaCompare
{
    private const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    /** @var array<string, array<string, object>> new table => column => info */
    private array $target = [];

    public function compare(ConnectionInterface $legacy, bool $measure = true): array
    {
        $map = config('legacy_schema_map.tables', []);
        $framework = config('legacy_schema_map.framework_tables', []);
        $this->target = $this->columns(DB::connection(), DB::connection()->getDatabaseName());
        $legacyColumns = $this->columns($legacy, $legacy->getDatabaseName());
        $prefix = (string) $legacy->getTablePrefix();

        $tables = [];
        $problems = [];
        $summary = ['tables' => 0, 'columns' => 0, 'mapped' => 0, 'custom' => 0, 'derived' => 0, 'archived' => 0, 'secret' => 0, 'unmapped' => 0, 'missingTargets' => 0, 'tooLong' => 0];

        foreach ($legacyColumns as $physical => $columns) {
            $table = $prefix !== '' && str_starts_with($physical, $prefix) ? substr($physical, strlen($prefix)) : $physical;
            if (in_array($table, $framework, true)) {
                $tables[] = ['table' => $table, 'rows' => $this->rows($legacy, $table), 'disposition' => 'framework', 'columns' => []];

                continue;
            }
            $summary['tables']++;
            $tableMap = $map[$table] ?? null;
            if ($tableMap === null) {
                $problems[] = $this->problem('error', 'UNMAPPED_TABLE', $table, null, "The old database has a table `$table` that config/legacy_schema_map.php does not describe. Its rows are still copied by the archive step, but decide where its data belongs and add it to the map.");
            }

            $rows = $this->rows($legacy, $table);
            $out = [];
            foreach ($columns as $name => $info) {
                $summary['columns']++;
                $destinations = (array) ($tableMap[$name] ?? []);
                $entry = [
                    'column' => $name,
                    'type' => $info->column_type,
                    'nullable' => $info->is_nullable === 'YES',
                    'destinations' => [],
                    'status' => 'ok',
                ];
                if ($destinations === []) {
                    $entry['status'] = 'unmapped';
                    $summary['unmapped']++;
                    if ($tableMap !== null) {
                        $problems[] = $this->problem('error', 'UNMAPPED_COLUMN', $table, $name, "Old column `$table.$name` ({$info->column_type}) has no destination in config/legacy_schema_map.php. It is only kept in the archive until it is mapped.");
                    }
                }

                foreach ($destinations as $dest) {
                    $d = $this->destination($dest);
                    if ($d['kind'] === 'column' || $d['kind'] === 'custom') {
                        $target = $this->target[$d['table']][$d['column']] ?? null;
                        $d['exists'] = $target !== null;
                        $d['targetType'] = $target?->column_type;
                        if ($target === null) {
                            $entry['status'] = 'missing_target';
                            $summary['missingTargets']++;
                            $problems[] = $this->problem('error', 'MISSING_TARGET', $table, $name, "`$table.$name` is mapped to `{$d['table']}.{$d['column']}`, which does not exist in this app. Run `php artisan migrate`, or fix the map.");
                        } elseif ($d['kind'] === 'column' && $measure && $rows > 0) {
                            $check = $this->fits($legacy, $physical, $name, $info, $target);
                            if ($check !== null) {
                                $d['check'] = $check;
                                if ($check['severity'] === 'error') {
                                    $entry['status'] = 'too_long';
                                    $summary['tooLong']++;
                                }
                                $problems[] = $this->problem($check['severity'], $check['code'], $table, $name, "`$table.$name` -> `{$d['table']}.{$d['column']}`: {$check['message']}", $check);
                            }
                        }
                    }
                    $summary[match ($d['kind']) {
                        'column' => 'mapped', 'custom' => 'custom', 'derived' => 'derived', 'secret' => 'secret', default => 'archived',
                    }]++;
                    $entry['destinations'][] = $d;
                }
                $out[] = $entry;
            }

            foreach (array_diff(array_keys($tableMap ?? []), array_keys($columns)) as $absent) {
                $problems[] = $this->problem('info', 'MAP_COLUMN_ABSENT', $table, $absent, "The map describes `$table.$absent`, which this old database does not have. Nothing to migrate for it.");
            }

            $tables[] = ['table' => $table, 'rows' => $rows, 'disposition' => $tableMap === null ? 'unmapped' : 'mapped', 'columns' => $out];
        }

        foreach (array_diff(array_keys($map), array_map(fn ($t) => $t['table'], $tables)) as $missing) {
            $problems[] = $this->problem('info', 'MAP_TABLE_ABSENT', $missing, null, "The map describes `$missing`, which this old database does not have.");
        }

        return ['summary' => $summary, 'tables' => $tables, 'problems' => $problems];
    }

    /** @return array{kind:string, table?:string, column?:string, key?:string, note?:string, raw:string} */
    public function destination(string $dest): array
    {
        if (preg_match('/^(derived|archive|secret):\s*(.*)$/s', $dest, $m)) {
            return ['kind' => $m[1], 'note' => $m[2], 'raw' => $dest];
        }
        if (preg_match('/^custom:([a-z0-9_]+)\.([a-z0-9_]+)\.(.+)$/i', $dest, $m)) {
            return ['kind' => 'custom', 'table' => $m[1], 'column' => $m[2], 'key' => $m[3], 'raw' => $dest];
        }
        if (preg_match('/^([a-z0-9_]+)\.([a-z0-9_]+)$/i', $dest, $m)) {
            return ['kind' => 'column', 'table' => $m[1], 'column' => $m[2], 'raw' => $dest];
        }

        return ['kind' => 'invalid', 'note' => 'Not a valid destination', 'raw' => $dest];
    }

    /** Does the REAL old data fit the target column? null = fine / not comparable. */
    private function fits(ConnectionInterface $legacy, string $table, string $column, object $from, object $to): ?array
    {
        try {
            if (in_array($to->data_type, self::TEXT_TYPES, true) && $to->character_maximum_length !== null) {
                $limit = (int) $to->character_maximum_length;
                if ($from->character_maximum_length !== null && (int) $from->character_maximum_length <= $limit) {
                    return null;
                }
                $q = $legacy->table($table)->whereRaw('CHAR_LENGTH(TRIM(`' . $column . '`)) > ?', [$limit]);
                $over = (clone $q)->count();
                if ($over === 0) {
                    return null;
                }
                $longest = (int) $legacy->table($table)->max(DB::raw('CHAR_LENGTH(TRIM(`' . $column . '`))'));

                return ['severity' => 'error', 'code' => 'DATA_TOO_LONG', 'rows' => $over, 'longest' => $longest, 'limit' => $limit,
                    'message' => "$over old value(s) are longer than $limit characters (longest $longest). They would be cut short; widen the target column or clean the data (the archive keeps the full value)."];
            }
            if ($from->data_type === 'decimal' && $to->data_type === 'decimal'
                && ((int) $from->numeric_precision - (int) $from->numeric_scale > (int) $to->numeric_precision - (int) $to->numeric_scale || (int) $from->numeric_scale > (int) $to->numeric_scale)) {
                return ['severity' => 'warning', 'code' => 'PRECISION_RISK', 'from' => $from->column_type, 'to' => $to->column_type,
                    'message' => "old type {$from->column_type} is wider than {$to->column_type}; check the largest amounts."];
            }
        } catch (Throwable) {
        }

        return null;
    }

    /** @return array<string, array<string, object>> */
    private function columns(ConnectionInterface $connection, string $database): array
    {
        $out = [];
        $rows = $connection->select(
            'SELECT table_name AS t, column_name AS c, column_type, data_type, is_nullable, character_maximum_length, numeric_precision, numeric_scale
               FROM information_schema.columns WHERE table_schema = ? ORDER BY table_name, ordinal_position',
            [$database]
        );
        foreach ($rows as $r) {
            $r = (object) array_change_key_case((array) $r, CASE_LOWER);
            $out[$r->t][$r->c] = $r;
        }

        return $out;
    }

    private function rows(ConnectionInterface $legacy, string $table): ?int
    {
        try {
            return $legacy->table($table)->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function problem(string $severity, string $code, string $table, ?string $column, string $message, array $context = []): array
    {
        return ['severity' => $severity, 'code' => $code, 'table' => $table, 'column' => $column, 'message' => $message, 'context' => $context];
    }
}
