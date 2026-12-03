<?php

namespace App\Modules\Result\Jobs;

use App\Models\User;
use App\Modules\Result\Services\GradingEngineService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Post-publish CGPA / term-summary recompute (CREDIT_WEIGHTED_GPA, SIMPLE_AVERAGE, PASS_FAIL per the student's scheme). */
class RecomputeAggregatesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @param list<int> $studentIds */
    public function __construct(public readonly int $semesterId, public readonly array $studentIds, public readonly int $actorId)
    {
    }

    public function handle(GradingEngineService $engine): void
    {
        $actor = User::query()->findOrFail($this->actorId);
        $engine->recomputeAggregates($this->semesterId, collect($this->studentIds), $actor);
    }
}
