<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\LegacyMigration\LegacyMigrationRun;
use Illuminate\Support\Facades\Artisan;

/**
 * Starts a run the same way an operator would on the server:
 *   php artisan odl:legacy-migrate <step> [--dry-run] [--limit=N] --run=<id>
 *
 * runner "process" (default): a detached background process (nohup ... &),
 * so the web request returns at once and the run survives it. Works with
 * QUEUE_CONNECTION=sync; no queue worker needed. Its stdout/stderr also go
 * to the run's log, so even a fatal PHP error is visible in the console.
 * runner "inline": inside the request - tests and local only.
 */
class RunLauncher
{
    public static function argumentsFor(LegacyMigrationRun $run): array
    {
        $args = [$run->step, '--run=' . $run->id, '--no-ansi', '--no-interaction'];
        if ($run->dry_run) {
            $args[] = '--dry-run';
        }
        if ($run->row_limit !== null) {
            $args[] = '--limit=' . (int) $run->row_limit;
        }

        return $args;
    }

    public static function commandFor(LegacyMigrationRun $run): string
    {
        if ($run->selectedEmails() !== null) {
            return '(selected people: ' . implode(' + ', $run->stepsToRun()) . ' for ' . count($run->selectedEmails()) . ' email(s); start it again from the portal)';
        }
        return 'php artisan odl:legacy-migrate ' . implode(' ', array_filter(
            self::argumentsFor($run),
            fn ($a) => ! in_array($a, ['--no-ansi', '--no-interaction'], true) && ! str_starts_with($a, '--run='),
        ));
    }

    public static function canExec(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('exec') && ! in_array('exec', $disabled, true);
    }

    public function launch(LegacyMigrationRun $run): void
    {
        $log = $run->logPath();
        if (! is_dir(dirname($log))) {
            mkdir(dirname($log), 0775, true);
        }
        file_put_contents($log, '');   // a fresh log per run

        if (config('legacy_migration.runner') === 'inline') {
            $params = ['step' => $run->step, '--run' => $run->id];
            if ($run->dry_run) {
                $params['--dry-run'] = true;
            }
            if ($run->row_limit !== null) {
                $params['--limit'] = (int) $run->row_limit;
            }
            Artisan::call('odl:legacy-migrate', $params);

            return;
        }

        // Shared/cPanel hosts often disable exec(). Then the run could never
        // start: fail it now with the way out, instead of leaving it queued.
        if (! self::canExec()) {
            $message = 'This server does not allow PHP to start background processes (exec is disabled). Run this step over SSH instead: '
                . self::commandFor($run) . ' - the run appears on this screen as it goes.';
            $run->forceFill(['status' => LegacyMigrationRun::FAILED, 'error' => $message, 'finished_at' => now()])->save();
            file_put_contents($log, $message . PHP_EOL, FILE_APPEND);

            return;
        }

        // Every argument is escaped; none is free text (step is an enum key,
        // run id and limit are integers).
        $command = sprintf(
            'cd %s && nohup %s artisan odl:legacy-migrate %s >> %s 2>&1 &',
            escapeshellarg(base_path()),
            escapeshellarg((string) config('legacy_migration.php_binary')),
            implode(' ', array_map('escapeshellarg', self::argumentsFor($run))),
            escapeshellarg($log),
        );
        exec($command);
    }
}
