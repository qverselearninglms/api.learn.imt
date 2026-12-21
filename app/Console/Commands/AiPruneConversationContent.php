<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Enforces the saved AI conversation retention period while keeping request metrics (2026-12-07). */
final class AiPruneConversationContent extends Command
{
    protected $signature = 'ai:prune-conversations';
    protected $description = 'Delete AI conversation messages older than the configured retention period';

    public function handle(): int
    {
        if (!Schema::hasTable('ai_global_settings') || !Schema::hasTable('ai_messages')) return self::SUCCESS;
        $days = (int) (DB::table('ai_global_settings')->value('retention_days') ?: 180);
        $deleted = DB::table('ai_messages')->where('created_at', '<', now()->subDays(max(1, $days)))->delete();
        $this->info("Deleted {$deleted} expired AI messages; request metrics were retained.");
        return self::SUCCESS;
    }
}
