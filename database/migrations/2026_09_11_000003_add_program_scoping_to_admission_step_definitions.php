<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Program Platform §A — an institution running Degree, Foundational,
 * and Part-Time side by side needs different admission workflows/forms per
 * program (or per program category), not one hardcoded global set. Two
 * nullable scope columns; null on both means "institution-wide default" —
 * every existing row keeps that meaning unchanged, so an institution that
 * never creates a scoped override behaves identically to today.
 *
 * Widens the (group, step_key) unique constraint to include the two new
 * columns, same explicit-short-name + existence-guarded treatment as
 * 2026_09_10_000001_composite_unique_moodle_sync_assessments.php — 4
 * columns would exceed MySQL's 64-char auto-generated index name limit,
 * the same problem that migration hit.
 */
return new class extends Migration
{
    private const OLD_INDEX = 'admission_step_definitions_group_step_key_unique';
    private const NEW_INDEX = 'admission_step_defs_group_key_scope_unique';

    public function up(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->enum('program_category', ['DEGREE', 'POSTGRADUATE', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL', 'FOUNDATIONAL', 'PART_TIME'])->nullable()->after('step_key');
            $table->unsignedInteger('program_id')->nullable()->after('program_category');
            $table->index('program_id');
        });

        if ($this->indexExists(self::OLD_INDEX)) {
            Schema::table('admission_step_definitions', function (Blueprint $table) {
                $table->dropUnique(self::OLD_INDEX);
            });
        }

        if (! $this->indexExists(self::NEW_INDEX)) {
            Schema::table('admission_step_definitions', function (Blueprint $table) {
                $table->unique(['group', 'step_key', 'program_category', 'program_id'], self::NEW_INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->indexExists(self::NEW_INDEX)) {
            Schema::table('admission_step_definitions', function (Blueprint $table) {
                $table->dropUnique(self::NEW_INDEX);
            });
        }

        if (! $this->indexExists(self::OLD_INDEX)) {
            Schema::table('admission_step_definitions', function (Blueprint $table) {
                $table->unique(['group', 'step_key'], self::OLD_INDEX);
            });
        }

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropColumn(['program_category', 'program_id']);
        });
    }

    private function indexExists(string $indexName): bool
    {
        return collect(DB::select('SHOW INDEX FROM admission_step_definitions WHERE Key_name = ?', [$indexName]))->isNotEmpty();
    }
};
