<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Assessments\Services\AssessmentsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * AssessmentsService::listForStudent() (and every other student-facing
 * assessments read) only ever queries the LOCAL moodle_sync_assessments
 * table — nothing pulls it from Moodle automatically. The only way it
 * ever got populated was an admin manually calling POST
 * /assessments/sync-all, which nobody had ever done — real students with
 * real assignments on Moodle saw "No assessments found" on the portal
 * indefinitely, with no bug in either system, just nothing ever wiring
 * them together. Runs the exact same syncAll() an admin would trigger by
 * hand, attributed to the same control@run.qverse.engine system account
 * used elsewhere for scheduled/system-triggered actions in this app.
 *
 * Bug fixed 2026-09-17: this looked up control@qverse.engine, which has
 * never existed in production (only control@run.qverse.engine does, per
 * the actual deploy bootstrap in .github/workflows/deploy.yml) — confirmed
 * live via GET /users?search=control. So on top of never running
 * automatically before this file existed, it has ALSO been silently
 * failing every single scheduled run since it was deployed — the WARNING
 * this logs on that path was itself invisible, since production's
 * LOG_LEVEL=error setting discards anything below ERROR.
 */
class SyncAssessmentsFromMoodle extends Command
{
    protected $signature = 'assessments:sync-all';

    protected $description = 'Pull every synced course\'s assessments from Moodle into moodle_sync_assessments';

    public function handle(AssessmentsService $assessments): int
    {
        $system = User::query()->where('email', 'control@run.qverse.engine')->first();

        if ($system === null) {
            $this->error('control@run.qverse.engine system account not found - skipping.');
            Log::warning('assessments:sync-all skipped - system account not found');

            return self::FAILURE;
        }

        $result = $assessments->syncAll($system);
        $this->info('Assessments sync triggered: ' . ($result['message'] ?? 'done'));

        return self::SUCCESS;
    }
}
