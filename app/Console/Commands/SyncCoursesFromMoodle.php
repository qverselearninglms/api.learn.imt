<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Found live 2026-09-17: a part-time student saw "0 open offerings" for
 * course registration despite real courses existing in Moodle — the entire
 * courses/course_offerings tables were empty in production because
 * CourseSyncController::pull() only ever ran when an admin called it by
 * hand, which had never happened for this deployment. Same shape of bug as
 * SyncAssessmentsFromMoodle: nothing pulled new Moodle courses in
 * automatically, so a course created in Moodle today would need the exact
 * same manual intervention to ever reach a student's registration screen.
 * Runs the same pullCourses() an admin would trigger via
 * POST /moodle-sync/courses/pull, attributed to the control@run.qverse.engine
 * system account used elsewhere for scheduled/system-triggered actions.
 */
class SyncCoursesFromMoodle extends Command
{
    protected $signature = 'moodle:sync-courses';

    protected $description = 'Pull any new or updated Moodle courses into the local course catalog';

    public function handle(MoodleSyncService $sync): int
    {
        $system = User::query()->where('email', 'control@run.qverse.engine')->first();

        if ($system === null) {
            $this->error('control@run.qverse.engine system account not found - skipping.');
            Log::warning('moodle:sync-courses skipped - system account not found');

            return self::FAILURE;
        }

        $result = $sync->pullCourses($system);
        $this->info('Course sync: ' . json_encode($result));

        return self::SUCCESS;
    }
}
