<?php

namespace App\Console\Commands;

use App\Modules\LegacyMigration\Reconcile\OldPortalReconcileService;
use Illuminate\Console\Command;
use Throwable;

/** Daily (2026-11-26): copy reg numbers the old portal has issued onto students that have none. */
class FillOldRegNumbers extends Command
{
    protected $signature = 'legacy:fill-old-reg-numbers';

    protected $description = 'Fill students\' old reg numbers from the old portal (where the portal has none)';

    public function handle(OldPortalReconcileService $reconcile): int
    {
        try {
            $this->info($reconcile->fillOldRegNumbers().' old reg number(s) filled.');
        } catch (Throwable $e) {
            $this->warn('The old portal could not be read: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
