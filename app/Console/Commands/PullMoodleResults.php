<?php

namespace App\Console\Commands;

use App\Models\Academic\Semester;
use App\Models\Result\ResultPolicy;
use App\Modules\Result\Services\GradePullService;
use Illuminate\Console\Command;

/** Scheduled auto-pull: every major program with result_policies.auto_pull_enabled, for its active semesters. */
class PullMoodleResults extends Command
{
    protected $signature = 'results:pull-moodle';

    protected $description = 'Queue a Moodle grade pull for every major program with auto-pull enabled';

    public function handle(GradePullService $pulls): int
    {
        foreach (ResultPolicy::query()->where('auto_pull_enabled', true)->get() as $policy) {
            // The active semester, and (2026-11-25) any unlocked semester that
            // ended in the last 120 days: only one semester is active now, but
            // the previous one is often still being graded.
            $semesters = Semester::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere(fn ($r) => $r->whereNull('locked_at')->where('end_date', '>=', now()->subDays(120))->where('start_date', '<=', now())))
                ->whereHas('academicSession', fn ($q) => $q->where('major_program_id', $policy->major_program_id))->get();

            foreach ($semesters as $semester) {
                $job = $pulls->start(null, $semester->id, $policy->major_program_id);
                $this->info("Major program {$policy->major_program_id} / semester {$semester->id}: job {$job->id}, {$job->offerings_total} offerings");
            }
        }

        return self::SUCCESS;
    }
}
