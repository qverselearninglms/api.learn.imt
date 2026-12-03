<?php

namespace App\Console\Commands;

use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\User;
use App\Modules\Result\Services\GradingEngineService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Backend brief item 5 (2026-09-28): "add a nightly catch-up job" — GPA/CGPA
 * recompute already runs per-event on publish/amend (PublishService's
 * RecomputeAggregatesJob), this is the sweep for whatever slipped through
 * it (a queued job that failed, a grade published before that wiring
 * existed). Finds every (student, semester) pair with a PUBLISHED grade
 * but no cgpa_history row at all, and recomputes just those.
 */
class RecomputeMissingCgpa extends Command
{
    protected $signature = 'results:recompute-missing-cgpa';

    protected $description = 'Recompute CGPA for every student/semester with published results but no CGPA history row yet';

    public function handle(GradingEngineService $engine): int
    {
        $pairs = Grade::query()
            ->where('status', 'PUBLISHED')
            ->select('student_id', 'semester_id')
            ->distinct()
            ->get();

        $existing = CgpaHistory::query()
            ->select('student_id', 'semester_id')
            ->get()
            ->map(fn ($r) => "{$r->student_id}:{$r->semester_id}")
            ->flip();

        $missing = $pairs->filter(fn ($p) => ! $existing->has("{$p->student_id}:{$p->semester_id}"));

        $this->info("Recomputing {$missing->count()} student/semester pair(s) with no CGPA history...");

        $systemActorId = (int) (User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->value('id') ?? 1);
        $actor = User::query()->find($systemActorId);
        if ($actor === null) {
            $this->error('No super_admin user found to attribute the recompute to; aborting.');

            return self::FAILURE;
        }

        $done = 0;
        foreach ($missing->groupBy('semester_id') as $semesterId => $rows) {
            try {
                $engine->recomputeAggregates((int) $semesterId, $rows->pluck('student_id'), $actor);
                $done += $rows->count();
            } catch (Throwable $e) {
                Log::warning('results:recompute-missing-cgpa failed for one semester', ['semesterId' => $semesterId, 'error' => $e->getMessage()]);
            }
        }

        $this->info("Recomputed {$done} pair(s).");

        return self::SUCCESS;
    }
}
