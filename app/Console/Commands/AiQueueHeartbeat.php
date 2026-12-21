<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Record that the cron-managed AI queue worker has been invoked (2026-12-08). */
final class AiQueueHeartbeat extends Command
{
    protected $signature = 'ai:queue-heartbeat';
    protected $description = 'Record the AI queue worker heartbeat';

    public function handle(): int
    {
        if (Schema::hasTable('ai_worker_heartbeats')) DB::table('ai_worker_heartbeats')->updateOrInsert(['worker' => 'database-ai'], ['last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        return self::SUCCESS;
    }
}
