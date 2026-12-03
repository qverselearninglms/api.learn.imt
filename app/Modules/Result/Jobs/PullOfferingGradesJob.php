<?php

namespace App\Modules\Result\Jobs;

use App\Models\Course\CourseOffering;
use App\Models\Result\GradePullJob;
use App\Modules\Result\Services\MoodleGradePuller;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** One offering's Moodle pull, unique per offering, retried with backoff (contract: rule 5). */
class PullOfferingGradesJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $pullJobId, public readonly int $offeringId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->offeringId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(MoodleGradePuller $puller): void
    {
        $job = GradePullJob::query()->find($this->pullJobId);
        if ($job === null) {
            return;
        }
        if ($job->status === 'QUEUED') {
            $job->update(['status' => 'RUNNING', 'started_at' => now()]);
        }

        $stats = $puller->pull(CourseOffering::query()->with('moodleSyncCourse')->findOrFail($this->offeringId));
        \App\Models\Result\ResultSheet::forOffering($this->offeringId)->update(['last_pull_job_id' => $this->pullJobId]);

        GradePullJob::query()->whereKey($this->pullJobId)->update([
            'offerings_done' => DB::raw('offerings_done + 1'),
            'rows_created' => DB::raw('rows_created + '.(int) $stats['created']),
            'rows_updated' => DB::raw('rows_updated + '.(int) $stats['updated']),
        ]);
        $this->finalize();
    }

    public function failed(Throwable $e): void
    {
        $job = GradePullJob::query()->find($this->pullJobId);
        if ($job === null) {
            return;
        }
        $errors = $job->error_summary ?? [];
        $errors[] = ['offeringId' => $this->offeringId, 'message' => mb_substr($e->getMessage(), 0, 300)];
        $job->update(['error_summary' => $errors, 'offerings_done' => $job->offerings_done + 1]);
        $this->finalize();
    }

    private function finalize(): void
    {
        $job = GradePullJob::query()->find($this->pullJobId);
        if ($job === null || $job->offerings_done < $job->offerings_total) {
            return;
        }

        $failures = count($job->error_summary ?? []);
        $job->update([
            'status' => $failures === 0 ? 'COMPLETED' : ($failures >= $job->offerings_total ? 'FAILED' : 'PARTIAL'),
            'finished_at' => now(),
        ]);
    }
}
