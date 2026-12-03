<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

abstract class Step
{
    abstract public function key(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** Legacy tables this step reads (for the "legacy records" count). */
    abstract public function legacyTables(): array;

    /** legacy_id_map entities this step creates (for the "migrated" count). */
    public function entities(): array
    {
        return [];
    }

    /** preflight / verify never write to the new app's tables. */
    public function readOnly(): bool
    {
        return false;
    }

    abstract public function run(RunContext $ctx, Lookups $lookups): void;

    public function legacyCount(ConnectionInterface $legacy): ?int
    {
        try {
            $total = 0;
            foreach ($this->legacyTables() as $table) {
                if ($legacy->getSchemaBuilder()->hasTable($table)) {
                    $total += $legacy->table($table)->count();
                }
            }

            return $total;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Walk a legacy table by id in chunks, honouring the run's row limit,
     * ticking progress and checking for cancel between records.
     *
     * @param  callable(object):void  $each
     * @param  (callable(Builder):void)|null  $scope  extra where-clauses
     */
    protected function eachLegacy(RunContext $ctx, string $table, callable $each, ?callable $scope = null, ?string $label = null): void
    {
        $base = $ctx->legacy->table($table);
        if ($scope !== null) {
            $scope($base);
        }
        $this->limitToSelected($ctx, $table, $base);

        $total = (clone $base)->count();
        $limit = $ctx->limit();
        if ($limit !== null) {
            $total = min($total, $limit);
        }
        $ctx->setTotal($total, $label ?? $table);
        $ctx->line(sprintf('%s: %d record(s) to process%s.', $label ?? $table, $total, $limit !== null ? " (limited to $limit)" : ''));

        $seen = 0;
        $chunk = max(50, (int) config('legacy_migration.chunk', 500));
        (clone $base)->orderBy('id')->chunkById($chunk, function ($rows) use ($ctx, $each, $limit, &$seen) {
            foreach ($rows as $row) {
                if ($limit !== null && $seen >= $limit) {
                    return false;
                }
                $seen++;
                $each($row);
                $ctx->tick();
            }

            return true;
        });
        $ctx->checkpoint();
    }

    /**
     * A run limited to selected people (2026-11-13) only walks their rows:
     * by email where the table has one, else by user_id (payment_logs and
     * enrollments point at application_payments.id or users.id).
     */
    protected function limitToSelected(RunContext $ctx, string $table, Builder $query): void
    {
        $emails = $ctx->selectedEmails();
        if ($emails === null) {
            return;
        }
        if ($this->legacyHas($ctx, $table, 'email')) {
            $query->whereIn(DB::raw('LOWER(TRIM(email))'), $emails);

            return;
        }
        if ($this->legacyHas($ctx, $table, 'user_id')) {
            $ids = [];
            foreach (['application_payments', 'users'] as $people) {
                if ($this->legacyHas($ctx, $people, 'email')) {
                    $ids = array_merge($ids, $ctx->legacy->table($people)->whereIn(DB::raw('LOWER(TRIM(email))'), $emails)->pluck('id')->all());
                }
            }
            $query->whereIn('user_id', $ids === [] ? [0] : array_values(array_unique($ids)));

            return;
        }
        // Nothing ties this table to a person: a selected run leaves it alone.
        $query->whereRaw('1 = 0');
    }

    protected function legacyHas(RunContext $ctx, string $table, ?string $column = null): bool
    {
        try {
            $schema = $ctx->legacy->getSchemaBuilder();

            return $column === null ? $schema->hasTable($table) : $schema->hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }

    protected function newHas(string $table, string $column): bool
    {
        return Schema::hasColumn($table, $column);
    }
}
