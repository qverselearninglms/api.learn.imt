<?php

namespace Tests\Feature\Academic;

use App\Models\Academic\Program;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-10-07 — NATIONAL_DIPLOMA / HIGHER_NATIONAL_DIPLOMA added. Guards the
 * drift that made this change necessary: Program::CATEGORIES (what the API
 * validates) and both DB enum columns (what MySQL accepts) must stay identical.
 */
class ProgramCategoryEnumTest extends TestCase
{
    /** @return list<string> */
    private function enumValues(string $table): array
    {
        $type = DB::selectOne(
            'SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, 'program_category']
        )->t;
        preg_match_all("/'([^']+)'/", $type, $m);

        return $m[1];
    }

    public function test_db_enums_match_the_canonical_category_list(): void
    {
        $this->assertContains('NATIONAL_DIPLOMA', Program::CATEGORIES);
        $this->assertContains('HIGHER_NATIONAL_DIPLOMA', Program::CATEGORIES);

        foreach (['programs', 'admission_step_definitions'] as $table) {
            $this->assertEqualsCanonicalizing(Program::CATEGORIES, $this->enumValues($table), "$table.program_category is out of sync with Program::CATEGORIES");
        }
    }
}
