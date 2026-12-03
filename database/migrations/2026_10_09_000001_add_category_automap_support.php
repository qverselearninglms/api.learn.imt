<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Moodle category auto-map (2026-10-09). Everything here is additive.
 *
 *  - major_programs.structure_profile — which kind of academic node each
 *    depth of this major program's Moodle tree is (see
 *    App\Modules\MoodleSync\Support\StructureProfile). No profile = auto-map
 *    is unavailable for that major program, so degree/PG setups are untouched.
 *  - academic_units.term_number — a "1st Semester" category is a curriculum
 *    slot that repeats every session, not one dated Semester row.
 *    academic_units.semester_id is UNIQUE, so only one category in the whole
 *    tree could ever link to "First Semester 2025/26"; a polytechnic tree has
 *    one under every ND I / ND II / HND I / HND II of every department.
 *    These units store term_number (1, 2, 3) instead and leave semester_id null.
 *  - moodle_sync_categories.suggested_* — what auto-map preview proposes for
 *    each unmapped category, kept on the row so the needs-mapping list can
 *    show it.
 *  - ND I / ND II / HND I / HND II levels (numeric 100–400, so promotion
 *    order keeps working). Skipped, with a log warning, if that name or
 *    numeric value is already taken.
 *  - feature_registry row `moodle_category_automap`, default OFF.
 */
return new class extends Migration
{
    private const LEVELS = [
        ['name' => 'ND I', 'numeric_value' => 100],
        ['name' => 'ND II', 'numeric_value' => 200],
        ['name' => 'HND I', 'numeric_value' => 300],
        ['name' => 'HND II', 'numeric_value' => 400],
    ];

    public function up(): void
    {
        Schema::table('major_programs', function (Blueprint $table) {
            $table->json('structure_profile')->nullable()->after('moodle_root_category_id');
        });

        Schema::table('academic_units', function (Blueprint $table) {
            $table->unsignedTinyInteger('term_number')->nullable()->after('semester_id');
            $table->index('term_number');
        });

        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->string('suggested_type_code', 30)->nullable()->after('moodle_visible');
            $table->string('suggested_code', 20)->nullable()->after('suggested_type_code');
            $table->unsignedTinyInteger('suggestion_confidence')->nullable()->after('suggested_code');
            $table->string('suggestion_reason', 255)->nullable()->after('suggestion_confidence');
        });

        $now = now();
        foreach (self::LEVELS as $level) {
            $taken = DB::table('levels')->where('name', $level['name'])->orWhere('numeric_value', $level['numeric_value'])->first();
            if ($taken !== null) {
                if ($taken->name !== $level['name']) {
                    Log::warning('Polytechnic level not seeded: numeric value already used', ['level' => $level['name'], 'numericValue' => $level['numeric_value'], 'usedBy' => $taken->name]);
                }
                continue;
            }
            DB::table('levels')->insert($level + ['created_at' => $now, 'updated_at' => $now]);
        }

        DB::table('feature_registry')->insertOrIgnore([
            'key' => 'moodle_category_automap',
            'label' => 'Moodle Category Auto-Map',
            'category' => 'integrations',
            'dependencies' => json_encode(['moodle_lms']),
            'default_enabled' => false,
        ]);
    }

    public function down(): void
    {
        DB::table('feature_registry')->where('key', 'moodle_category_automap')->delete();

        Schema::table('moodle_sync_categories', function (Blueprint $table) {
            $table->dropColumn(['suggested_type_code', 'suggested_code', 'suggestion_confidence', 'suggestion_reason']);
        });

        Schema::table('academic_units', function (Blueprint $table) {
            $table->dropIndex(['term_number']);
            $table->dropColumn('term_number');
        });

        Schema::table('major_programs', function (Blueprint $table) {
            $table->dropColumn('structure_profile');
        });

        // Levels are left in place: rows may already reference them.
    }
};
