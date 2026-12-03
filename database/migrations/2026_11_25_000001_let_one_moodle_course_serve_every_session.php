<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Curriculum offerings (2026-11-25): a course keeps one Moodle course for
 * every session. Each session's offering of the course links to that same
 * Moodle course, so moodle_sync_courses.moodle_course_id is no longer
 * unique (course_offering_id stays unique: one link per offering).
 *
 * Only an index changes; no row is touched. Safe to run twice.
 */
return new class extends Migration
{
    private const UNIQUE = 'moodle_sync_courses_moodle_course_id_unique';

    private const INDEX = 'moodle_sync_courses_moodle_course_id_index';

    public function up(): void
    {
        if (! Schema::hasTable('moodle_sync_courses')) {
            return;
        }
        if (! $this->hasIndex(self::INDEX)) {
            Schema::table('moodle_sync_courses', fn (Blueprint $t) => $t->index('moodle_course_id', self::INDEX));
        }
        if ($this->hasIndex(self::UNIQUE)) {
            Schema::table('moodle_sync_courses', fn (Blueprint $t) => $t->dropUnique(self::UNIQUE));
        }
    }

    public function down(): void
    {
        // Restoring the unique index would fail once a Moodle course serves
        // two sessions, so it is only put back when no Moodle course does.
        if (! Schema::hasTable('moodle_sync_courses') || $this->hasIndex(self::UNIQUE)) {
            return;
        }
        $shared = DB::table('moodle_sync_courses')->whereNotNull('moodle_course_id')
            ->groupBy('moodle_course_id')->havingRaw('COUNT(*) > 1')->exists();
        if (! $shared) {
            Schema::table('moodle_sync_courses', fn (Blueprint $t) => $t->unique('moodle_course_id', self::UNIQUE));
        }
    }

    private function hasIndex(string $name): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('moodle_sync_courses')"))->contains(fn ($i) => $i->name === $name);
        }

        return DB::select('SHOW INDEX FROM moodle_sync_courses WHERE Key_name = ?', [$name]) !== [];
    }
};
