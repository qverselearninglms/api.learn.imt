<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Support\Facades\DB;

/**
 * Step 2 - full copy of the old database.
 *
 * Every row of every business table of odl.esut.api is stored verbatim as
 * JSON in legacy_archive_rows (soft-deleted rows included). The later steps
 * move data into this app's own tables; this copy is the guarantee that
 * nothing is lost along the way - a column with no place in the new schema
 * (see config/legacy_schema_map.php, "archive") is still kept here, and the
 * old database can be switched off without losing history.
 *
 * Not copied: Laravel framework tables (config legacy_schema_map.framework_tables:
 * migrations, failed jobs, password-reset and API tokens) and secret columns
 * (password hashes, remember tokens): those are replaced by a marker. The
 * password hashes people actually log in with are carried over by the
 * staff/students/applicants steps.
 *
 * Re-running refreshes rows that changed on the old database since the last run.
 */
class ArchiveStep extends Step
{
    public function key(): string
    {
        return 'archive';
    }

    public function title(): string
    {
        return 'Full copy of the old database';
    }

    public function description(): string
    {
        return 'Copies every row of every old table, unchanged, into legacy_archive_rows (deleted rows included), so nothing is lost even where the new app has no column for it. Run it again just before go-live to pick up the latest changes.';
    }

    public function legacyTables(): array
    {
        try {
            return $this->tables(DB::connection(config('legacy_migration.connection')));
        } catch (\Throwable) {
            return [];
        }
    }

    public function entities(): array
    {
        return ['archive_row'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $secret = array_flip(config('legacy_schema_map.secret_columns', []));

        foreach ($this->tables($ctx->legacy) as $table) {
            if (! in_array('id', $ctx->legacy->getSchemaBuilder()->getColumnListing($table), true)) {
                $ctx->warning('ARCHIVE_NO_ID', 'archive_row', $table, null, "`$table` has no id column, so it cannot be archived row by row. Export it by hand if it matters.");

                continue;
            }

            $this->eachLegacy($ctx, $table, function ($row) use ($ctx, $table, $secret) {
                $data = (array) $row;
                foreach ($data as $column => $value) {
                    if (isset($secret[$column]) && $value !== null && $value !== '') {
                        $data[$column] = '[not archived: secret]';
                    }
                }
                $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $hash = hash('sha256', $json);

                if ($ctx->isDryRun()) {
                    $ctx->count('archive_row', 'created');

                    return;
                }
                $existing = DB::table('legacy_archive_rows')->where('legacy_table', $table)->where('legacy_id', (string) $row->id)->value('row_hash');
                if ($existing === $hash) {
                    $ctx->skip('archive_row', 'Already archived and unchanged since the last run.');

                    return;
                }
                $values = ['data' => $json, 'row_hash' => $hash, 'legacy_deleted_at' => $row->deleted_at ?? null, 'run_id' => $ctx->run->id, 'updated_at' => now()];
                if ($existing === null) {
                    $ctx->insert('legacy_archive_rows', ['legacy_table' => $table, 'legacy_id' => (string) $row->id, 'created_at' => now()] + $values);
                    $ctx->count('archive_row', 'created');
                } else {
                    DB::table('legacy_archive_rows')->where('legacy_table', $table)->where('legacy_id', (string) $row->id)->update($values);
                    $ctx->count('archive_row', 'updated');
                }
            }, null, "Archive $table");
        }
    }

    /** Old tables to copy: all of them, except Laravel framework tables. */
    public function tables(\Illuminate\Database\ConnectionInterface $legacy): array
    {
        $skip = config('legacy_schema_map.framework_tables', []);
        $prefix = (string) $legacy->getTablePrefix();
        $tables = [];
        foreach ($legacy->select('SHOW TABLES') as $row) {
            $name = (string) array_values((array) $row)[0];
            if ($prefix !== '' && str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
            }
            if (! in_array($name, $skip, true)) {
                $tables[] = $name;
            }
        }
        sort($tables);

        return $tables;
    }
}
