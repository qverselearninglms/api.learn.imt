<?php

namespace App\Console\Commands;

use App\Models\Course\CourseGroup;
use App\Models\User;
use App\Modules\Course\Services\CourseGroupService;
use Illuminate\Console\Command;

/**
 * Daily (2026-11-28): every active course group (General Studies...) picks
 * up new Moodle courses and sub-categories, keeps its courses on every
 * programme's curriculum, and has offerings linked to Moodle.
 */
class SyncCourseGroups extends Command
{
    protected $signature = 'courses:sync-course-groups';

    protected $description = 'Sync course groups (General Studies and similar) from their Moodle categories';

    public function handle(CourseGroupService $groups): int
    {
        $actor = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->first();
        if ($actor === null) {
            $this->error('No super admin to record the sync against.');

            return self::FAILURE;
        }
        foreach (CourseGroup::query()->where('is_active', true)->get() as $group) {
            $r = $groups->sync($group, $actor);
            $this->line("{$group->code}: {$r['coursesCreated']} new, {$r['coursesUpdated']} updated, {$r['offeringsCreated']} offering(s), {$r['linkedToMoodle']} linked.");
            foreach ($r['problems'] as $p) {
                $this->warn("  $p");
            }
        }

        return self::SUCCESS;
    }
}
