<?php

namespace App\Modules\MoodleSync\Services;

use App\Modules\MoodleSync\Exceptions\MoodleDbUnavailableException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to Moodle's own database (the `moodle` connection in
 * config/database.php), for the PULL side of moodle_sync_README.md's sync
 * domains. Deliberately exposes only `table()`/`select()` - no
 * insert/update/delete surface at all - so this class can never become the
 * thing that writes into Moodle's tables directly. Every PUSH (write) stays
 * on MoodleApiClient's web-service calls, same as before this connection
 * existed.
 *
 * Table names are passed WITHOUT the `mdl_` prefix - the connection's
 * `prefix` config applies it automatically (e.g. `table('user')` queries
 * `mdl_user`), matching how Laravel already does this for the app's own
 * connection.
 */
class MoodleDbReader
{
    private const CONNECTION = 'moodle';

    /** @param string $table Moodle table name without the mdl_ prefix, e.g. "user", "course", "grade_grades". */
    public function table(string $table): Builder
    {
        try {
            $connection = DB::connection(self::CONNECTION);
        } catch (\InvalidArgumentException $e) {
            // e.g. "Unsupported driver []." when MOODLE_DB_CONNECTION is blank in .env.
            throw new MoodleDbUnavailableException('The Moodle database connection is not configured: ' . $e->getMessage(), 0, $e);
        }

        return $connection->table($table);
    }

    /**
     * Confirms the connection is reachable and can see Moodle's own schema -
     * run this once after MOODLE_DB_* env vars are set, before relying on
     * anything else in this class.
     *
     * @return array{connected: bool, moodleVersion: string|null, error: string|null}
     */
    public function testConnection(): array
    {
        try {
            $version = DB::connection(self::CONNECTION)
                ->table('config')
                ->where('name', 'release')
                ->value('value');

            return ['connected' => true, 'moodleVersion' => $version, 'error' => null];
        } catch (\Throwable $e) {
            return ['connected' => false, 'moodleVersion' => null, 'error' => $e->getMessage()];
        }
    }
}
