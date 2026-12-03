<?php

namespace App\Console\Commands;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Modules\LegacyMigration\Services\LegacyMigrationService;
use App\Modules\LegacyMigration\Steps\StepCatalogue;
use App\Modules\LegacyMigration\Support\CancelledException;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\RunContext;
use App\Modules\LegacyMigration\Support\StepBlockedException;
use App\Modules\MoodleSync\Support\MoodleUserActions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs one step of the odl.esut.api -> this app migration.
 * docs/legacy-migration/RUNBOOK.md has the order and the go-live checklist.
 *
 *   php artisan odl:legacy-migrate preflight
 *   php artisan odl:legacy-migrate students --dry-run --limit=50
 *   php artisan odl:legacy-migrate students
 *
 * The super admin screen starts exactly this command in the background
 * (with --run=<id>); run from a terminal it records its own run, so the
 * screen shows it too.
 */
class LegacyMigrateCommand extends Command
{
    protected $signature = 'odl:legacy-migrate
        {step : preflight|structure|courses|staff|students|applicants|payments|enrollments|results|moodle_links|verify}
        {--dry-run : Do everything except write to the new app\'s tables}
        {--limit= : Only process this many records per table (dry runs)}
        {--run= : (internal) the legacy_migration_runs id started from the super admin screen}';

    protected $description = 'Migrate one step of the old ODL portal (odl.esut.api) into this app';

    public function handle(LegacyMigrationService $service): int
    {
        $step = (string) $this->argument('step');
        if (! in_array($step, StepCatalogue::keys(), true)) {
            $this->error("Unknown step \"$step\". Steps, in order: " . implode(', ', StepCatalogue::keys()));

            return self::INVALID;
        }

        $fromUi = $this->option('run') !== null;
        if ($fromUi) {
            $run = LegacyMigrationRun::query()->find((int) $this->option('run'));
            if ($run === null || $run->status !== LegacyMigrationRun::QUEUED) {
                $this->error('Run not found or already started.');

                return self::FAILURE;
            }
        } else {
            $dryRun = (bool) $this->option('dry-run');
            if (($reason = $service->blockedReason($step, $dryRun)) !== null) {
                $this->error($reason);

                return self::FAILURE;
            }
            if (($active = $service->activeRun()) !== null) {
                $this->error("Run #{$active->id} ({$active->step}) is still in progress.");

                return self::FAILURE;
            }
            $run = LegacyMigrationRun::query()->create([
                'step' => $step,
                'dry_run' => $dryRun,
                'row_limit' => $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null,
                'status' => LegacyMigrationRun::QUEUED,
            ]);
        }

        // In the background process stdout already goes to the log file.
        $ctx = new RunContext($run, $fromUi ? null : fn (string $line) => $this->line($line));
        $run->forceFill(['status' => LegacyMigrationRun::RUNNING, 'started_at' => now(), 'heartbeat_at' => now(), 'pid' => getmypid() ?: null])->save();
        $steps = $run->stepsToRun();
        $ctx->line(sprintf('Run #%d: %s%s started.', $run->id, implode(' + ', $steps), $run->dry_run ? ' (DRY RUN - nothing is written)' : ''));
        if (($selected = $run->selectedEmails()) !== null) {
            $ctx->line(sprintf('Only %d selected %s%s: %s', count($selected), count($selected) === 1 ? 'person' : 'people', isset($run->scope['label']) ? " ({$run->scope['label']})" : '', implode(', ', array_slice($selected, 0, 50)) . (count($selected) > 50 ? ', ...' : '')));
        }
        if (! StepCatalogue::get($step)->readOnly() && ($open = $service->openPreflightErrors()) !== []) {
            $ctx->line(sprintf(
                'NOTE: started with %d open preflight error(s): %s. They do not stop the run; affected records are reported as issues of this step.',
                array_sum($open),
                implode(', ', array_map(fn ($code, $n) => "$code x$n", array_keys($open), $open))
            ));
        }

        $status = LegacyMigrationRun::SUCCEEDED;
        $error = null;
        $transactionLevel = DB::transactionLevel();
        try {
            foreach ($steps as $key) {
                if (count($steps) > 1) {
                    $ctx->line('--- ' . StepCatalogue::get($key)->title() . ' ---');
                }
                $ctx->setStep($key);
                // Fresh lookups per step: an earlier step's cache may not know
                // the people it just created.
                StepCatalogue::get($key)->run($ctx, new Lookups($ctx));
            }
        } catch (CancelledException $e) {
            $status = LegacyMigrationRun::CANCELLED;
            $error = $e->getMessage();
        } catch (StepBlockedException $e) {
            $status = LegacyMigrationRun::FAILED;
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $status = LegacyMigrationRun::FAILED;
            $error = $e->getMessage() . ' (' . class_basename($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . ')';
            report($e);
        }

        while (DB::transactionLevel() > $transactionLevel) {
            DB::rollBack();
        }

        // VALID rows of an LMS users sheet: link each person to their LMS
        // account once this run has created (or found) their portal account.
        if (! $run->dry_run && ! empty($run->scope['links'])) {
            foreach ($run->scope['links'] as $email => $lms) {
                $userId = DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [$email])->value('id');
                $result = $userId === null
                    ? 'no portal account after this run (see the issues above)'
                    : MoodleUserActions::linkIds((int) $userId, (int) $lms['id'], (string) $lms['username'], (string) $lms['role']);
                $ctx->line("LMS link $email: $result");
            }
        }
        $ctx->flushIssues();
        $ctx->reportDroppedIssues();

        $counts = $ctx->counts();
        foreach ($counts as $entity => $c) {
            $ctx->line(sprintf('  %-18s created %6d  updated %6d  skipped %6d  failed %6d', $entity, $c['created'], $c['updated'], $c['skipped'], $c['failed']));
            foreach ($c['skipReasons'] ?? [] as $reason => $n) {
                $ctx->line(sprintf('  %-18s   skipped %6d: %s', '', $n, $reason));
            }
            foreach ($c['failReasons'] ?? [] as $code => $n) {
                $ctx->line(sprintf('  %-18s   failed  %6d: %s (see Issues)', '', $n, $code));
            }
        }
        $issues = $ctx->issueCounts();
        $ctx->line(sprintf('Issues: %d error(s), %d warning(s), %d info.', $issues['error'], $issues['warning'], $issues['info']));
        if ($error !== null) {
            $ctx->line(strtoupper($status) . ': ' . $error);
        }
        $ctx->line("Run #{$run->id} $status.");

        $run->forceFill([
            'status' => $status,
            'error' => $error,
            'counts' => $counts,
            'issue_counts' => $issues,
            'finished_at' => now(),
            'heartbeat_at' => now(),
            'pid' => null,
            'progress_current' => $status === LegacyMigrationRun::SUCCEEDED ? max($run->progress_current, $run->progress_total) : $run->progress_current,
        ])->save();

        return $status === LegacyMigrationRun::SUCCEEDED ? self::SUCCESS : self::FAILURE;
    }
}
