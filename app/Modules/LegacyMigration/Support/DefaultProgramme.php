<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;

/**
 * Where the migration puts people whose old record has no (valid)
 * department. By default the structure step makes "ODL General Studies"
 * for them; once that placeholder is merged into the real (LMS) programme
 * (2026-11-13), the id map must point the "default" bucket at the real
 * programme, or the next structure run makes the placeholder again and
 * applicants with no department fail with "programme ... was not migrated".
 */
final class DefaultProgramme
{
    /** @return list<string> what was pointed where */
    public static function pointAt(int $programId): array
    {
        $p = DB::table('programs')->where('id', $programId)->first(['id', 'code', 'department_id', 'degree_type']);
        if ($p === null) {
            throw new \RuntimeException("Programme #$programId does not exist.");
        }
        $notes = [];
        foreach (config('legacy_migration.program_types', []) as $type => $spec) {
            if (($spec['degree_type'] ?? null) === $p->degree_type) {
                self::put('program_key', "default:$type", 'program', 'programs', (int) $p->id);
                $notes[] = "people with no department ($type) -> programme {$p->code}";
            }
        }
        if ($notes === []) {
            throw new \RuntimeException("Programme {$p->code} has degree type \"{$p->degree_type}\", which matches none of legacy_migration.program_types.");
        }
        if ($p->department_id !== null) {
            self::put('default', 'department', 'department', 'departments', (int) $p->department_id);
            $notes[] = "default department -> #{$p->department_id}";
        }

        return $notes;
    }

    private static function put(string $legacyTable, string $legacyId, string $entity, string $newTable, int $newId): void
    {
        DB::table('legacy_id_map')->updateOrInsert(
            ['legacy_table' => $legacyTable, 'legacy_id' => $legacyId, 'entity' => $entity],
            ['new_table' => $newTable, 'new_id' => $newId, 'created_at' => now()],
        );
    }
}
