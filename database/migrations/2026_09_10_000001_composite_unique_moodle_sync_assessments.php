<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * moodle_assessment_id was globally unique on its own, but Moodle's
 * mod_assign and mod_quiz activities each have their own independent
 * auto-increment id sequence - an assignment and a quiz can legitimately
 * share the same numeric id. MoodleSyncService::pullAssessments() only
 * ever pulled assignments until now; adding quiz-pulling alongside it
 * (same session) would let a quiz upsert silently overwrite an
 * assignment row with the same id (or vice versa) under the old
 * single-column unique constraint. Widens it to (moodle_assessment_id,
 * assessment_type) instead, matching how pullAssessments() now matches
 * rows for both activity types.
 *
 * Explicit short index name - the auto-generated one
 * ("moodle_sync_assessments_moodle_assessment_id_assessment_type_unique")
 * is 70 characters, over MySQL's 64-character identifier limit, which
 * failed the first deploy attempt of this migration. Both steps check
 * for existence first so a retry after that partial failure (the DROP
 * may have already succeeded before the ADD failed) is safe to re-run.
 */
return new class extends Migration
{
    private const OLD_INDEX = 'moodle_sync_assessments_moodle_assessment_id_unique';
    private const NEW_INDEX = 'moodle_sync_assessments_assessment_id_type_unique';

    public function up(): void
    {
        if ($this->indexExists(self::OLD_INDEX)) {
            Schema::table('moodle_sync_assessments', function (Blueprint $table) {
                $table->dropUnique(self::OLD_INDEX);
            });
        }

        if (! $this->indexExists(self::NEW_INDEX)) {
            Schema::table('moodle_sync_assessments', function (Blueprint $table) {
                $table->unique(['moodle_assessment_id', 'assessment_type'], self::NEW_INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->indexExists(self::NEW_INDEX)) {
            Schema::table('moodle_sync_assessments', function (Blueprint $table) {
                $table->dropUnique(self::NEW_INDEX);
            });
        }

        if (! $this->indexExists(self::OLD_INDEX)) {
            Schema::table('moodle_sync_assessments', function (Blueprint $table) {
                $table->unique('moodle_assessment_id', self::OLD_INDEX);
            });
        }
    }

    private function indexExists(string $indexName): bool
    {
        return collect(DB::select('SHOW INDEX FROM moodle_sync_assessments WHERE Key_name = ?', [$indexName]))->isNotEmpty();
    }
};
