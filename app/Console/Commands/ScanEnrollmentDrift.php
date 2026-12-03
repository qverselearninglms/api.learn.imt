<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\MoodleSync\Services\EnrollmentDriftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ENROLLMENT_DRIFT.md §6 — "Scheduled job (recommended): daily at 02:00, so
 * the report is fresh each morning without anyone pressing a button."
 * Attributed to the same control@run.qverse.engine system account used by
 * SyncAssessmentsFromMoodle for scheduled/system-triggered actions.
 *
 * Bug fixed 2026-09-17: this looked up control@qverse.engine, which has
 * never existed in production (only control@run.qverse.engine does, per
 * the actual deploy bootstrap in .github/workflows/deploy.yml) — confirmed
 * live via GET /users?search=control, which returns
 * control@run.qverse.engine and control@parttime.program, nothing else.
 * So this command has been silently failing (returning FAILURE, logging a
 * WARNING that production's LOG_LEVEL=error setting then also silently
 * discarded) every single scheduled run since it was deployed.
 */
class ScanEnrollmentDrift extends Command
{
    protected $signature = 'moodle:scan-enrollment-drift';

    protected $description = 'Check every synced Moodle course for enrollment drift against the portal';

    public function handle(EnrollmentDriftService $drift): int
    {
        $system = User::query()->where('email', 'control@run.qverse.engine')->first();

        if ($system === null) {
            $this->error('control@run.qverse.engine system account not found - skipping.');
            Log::warning('moodle:scan-enrollment-drift skipped - system account not found');

            return self::FAILURE;
        }

        $result = $drift->startScan($system);
        $this->info('Enrollment drift scan started: ' . json_encode($result));

        return self::SUCCESS;
    }
}
