<?php

namespace App\Console\Commands;

use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Modules\Course\Services\CourseLecturerService;
use App\Modules\Course\Services\CurriculumOfferingService;
use Illuminate\Console\Command;

/**
 * Curriculum offerings (2026-11-25): make every session's course offerings
 * from the curriculum (each course's level and curriculum semester), reusing
 * each course's Moodle course. Runs daily; safe to run again.
 */
class GenerateCurriculumOfferings extends Command
{
    protected $signature = 'courses:generate-offerings {--session= : One session id (default: every session that has not ended)}';

    protected $description = 'Make course offerings from the curriculum for sessions that have not ended';

    public function handle(CurriculumOfferingService $curriculum, CourseLecturerService $lecturers): int
    {
        if ($this->option('session') !== null) {
            $session = AcademicSession::query()->find((int) $this->option('session'));
            if ($session === null) {
                $this->error('No such session.');

                return self::FAILURE;
            }
            $r = $curriculum->generateForSession($session);
            foreach ($r['semesters'] as $s) {
                $this->line("  {$session->name} {$s['name']} (term {$s['term']}): {$s['created']} new offering(s)");
            }
        } else {
            $r = $curriculum->generateUpcoming();
            $this->line("{$r['sessions']} session(s) checked.");
        }

        $this->info("{$r['created']} offering(s) created, {$r['linkedToMoodle']} linked to their course's Moodle course.");
        // Course lecturers (2026-11-27): on every offering of a session that
        // hasn't ended, and enrolled in the linked Moodle course.
        $actor = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->first();
        if ($actor !== null) {
            $l = $lecturers->applyAll($actor);
            $this->info("Course lecturers: {$l['added']} added to offerings, {$l['pushed']} recorded in Moodle, {$l['failed']} failed.");
        }

        if ($r['notPlaced'] > 0) {
            $this->warn("{$r['notPlaced']} active course(s) have no curriculum semester and can't be offered: set it on the Curriculum tab.");
        }

        return self::SUCCESS;
    }
}
