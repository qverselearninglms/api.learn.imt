<?php

namespace App\Modules\MoodleSync\Support;

use Illuminate\Support\Facades\DB;

/**
 * What still uses a faculty, department or programme, and removing one that
 * nothing uses (2026-11-13: the migration's "ODL General Studies" and
 * "Natural Sciences" rows). Every programme/department/faculty has a mirror
 * row in academic_units, and deleting it CASCADES to that mirror and to
 * everything under it (levels, semesters, their LMS category links), so:
 *   - the mirror is not counted as a use;
 *   - a row is never deleted while anything under its mirror is linked to
 *     an LMS category.
 */
final class StructureUsage
{
    public const UNIT_COLUMN = ['programs' => 'program_id', 'departments' => 'department_id', 'faculties' => 'faculty_id'];

    /** @var array<string, list<array{0: string, 1: string}>> */
    private array $refs = [];

    /** @var array<string, array<int, array<string, int>>> */
    private array $counts = [];

    /** @return list<array{0: string, 1: string}> [table, column] pairs with a foreign key to $table, the academic_units mirror left out */
    public function referencingColumns(string $table): array
    {
        return $this->refs[$table] ??= collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?',
            [$table]
        ))->map(fn ($r) => [(string) $r->t, (string) $r->c])
            ->reject(fn ($r) => $r[0] === 'academic_units' && $r[1] === (self::UNIT_COLUMN[$table] ?? ''))
            ->unique(fn ($r) => $r[0].'.'.$r[1])->values()->all();
    }

    /** @return array<string, int> "table.column" => rows using $id */
    public function uses(string $table, int $id): array
    {
        if (! isset($this->counts[$table])) {
            $all = [];
            foreach ($this->referencingColumns($table) as [$t, $c]) {
                foreach (DB::table($t)->whereNotNull($c)->groupBy($c)->selectRaw("`$c` as id, count(*) as n")->get() as $r) {
                    $all[(int) $r->id]["$t.$c"] = (int) $r->n;
                }
            }
            $this->counts[$table] = $all;
        }

        return $this->counts[$table][$id] ?? [];
    }

    /** True when the row's academic_units mirror, or anything under it, is linked to an LMS category. */
    public function subtreeInLms(string $table, int $id): bool
    {
        $ids = DB::table('academic_units')->where(self::UNIT_COLUMN[$table], $id)->pluck('id')->all();
        $seen = [];
        while ($ids !== []) {
            $ids = array_values(array_diff($ids, $seen));
            if ($ids === []) {
                break;
            }
            $seen = array_merge($seen, $ids);
            if (DB::table('moodle_sync_categories')->whereIn('academic_unit_id', $ids)->exists()) {
                return true;
            }
            $ids = DB::table('academic_units')->whereIn('parent_id', $ids)->pluck('id')->all();
        }

        return false;
    }

    /** Deletes the row when nothing uses it; returns null, or why it was kept. */
    public function deleteIfUnused(string $table, int $id): ?string
    {
        unset($this->counts[$table]);
        if (($uses = $this->uses($table, $id)) !== []) {
            return 'still used by '.collect($uses)->map(fn ($n, $k) => "$k: $n")->implode(', ');
        }
        if ($this->subtreeInLms($table, $id)) {
            return 'something under it is linked to an LMS category';
        }
        DB::transaction(function () use ($table, $id) {
            DB::table($table)->where('id', $id)->delete();
            DB::table('legacy_run_records')->where('new_table', $table)->where('new_id', $id)->delete();
            DB::table('legacy_id_map')->where('new_table', $table)->where('new_id', $id)->delete();
        });
        unset($this->counts[$table]);

        return null;
    }
}
