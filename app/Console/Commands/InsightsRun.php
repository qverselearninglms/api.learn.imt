<?php

namespace App\Console\Commands;

use App\Modules\Insights\Services\InsightEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/** Nightly insights pass: profiles, predictions, outcome labels, retraining (2026-12-14). */
final class InsightsRun extends Command
{
    protected $signature = 'insights:run';
    protected $description = 'Build user profiles, score students, label outcomes and retrain the insight models';

    public function handle(InsightEngine $engine): int
    {
        if (!Schema::hasTable('insight_settings')) return self::SUCCESS;
        $summary = $engine->run();
        $this->info('Insights run finished in '.$summary['seconds'].'s: '.$summary['profiles'].' profiles, '.$summary['students'].' students scored.');
        foreach ($summary['training'] ?? [] as $kind => $t) $this->line("  $kind: {$t['message']}");

        return self::SUCCESS;
    }
}
