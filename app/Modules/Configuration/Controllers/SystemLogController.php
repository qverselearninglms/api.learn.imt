<?php

namespace App\Modules\Configuration\Controllers;

use App\Console\Kernel as ConsoleKernel;
use App\Http\Controllers\Controller;
use App\Models\User;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Added 2026-09-17, direct request: there was no way to read this
 * application's own logs at all short of SSH access to the VPS, which
 * this session never had — meaning "did the FCMB/Credo webhook actually
 * fire" (or any other live-only question) had no way to be answered
 * from real evidence, only inference from database state. Read-only,
 * super_admin-only, and deliberately narrow: tails whichever day's
 * `storage/logs/laravel-{date}.log` Laravel's `daily` driver already
 * writes (config/logging.php, 14-day retention), with an optional
 * substring filter applied before tailing (so a search term like
 * "webhook" finds matches anywhere in the day's file, not just the very
 * last N raw lines).
 */
class SystemLogController extends Controller
{
    private const MAX_LINES = 2000;
    private const DEFAULT_LINES = 300;
    /** Safety cap so a runaway log file can't be read entirely into memory in one request. */
    private const MAX_BYTES_READ = 20 * 1024 * 1024;
    /**
     * Maps ?channel= to the daily-driver log filename prefix it corresponds
     * to in config/logging.php. 'laravel' (default channel) is genuinely
     * unreliable in production — LOG_LEVEL is set to 'error' there, so
     * anything below ERROR never reaches it — 'payments' is the dedicated,
     * hardcoded-'debug' channel added 2026-09-17 specifically so payment/
     * webhook trail logging survives that filter. Whitelisted rather than
     * accepting an arbitrary channel name to keep this to a fixed path glob.
     */
    private const CHANNEL_PREFIXES = [
        'laravel' => 'laravel',
        'payments' => 'payments',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        $lines = $request->filled('lines') ? min(self::MAX_LINES, max(1, $request->integer('lines'))) : self::DEFAULT_LINES;
        $search = $request->filled('search') ? $request->string('search')->toString() : null;

        $channel = $request->filled('channel') ? $request->string('channel')->toString() : 'laravel';

        // 'scheduler' isn't a logging.php channel at all — it's the flat,
        // never-rotated file every `->appendOutputTo(storage_path('logs/
        // scheduler.log'))` scheduled command in Kernel.php writes raw
        // Artisan console output to (no per-entry timestamp of its own, so
        // it's tailed by line, not by the Laravel log entry format below).
        // Added 2026-09-17 alongside the moodle:sync-courses command,
        // specifically to answer "does this box's cron even call `php
        // artisan schedule:run` at all" — an empty/missing file here is as
        // informative as a populated one.
        if ($channel === 'scheduler') {
            return $this->readFlatFile(storage_path('logs/scheduler.log'), $channel, $lines, $search);
        }

        abort_unless(isset(self::CHANNEL_PREFIXES[$channel]), Response::HTTP_UNPROCESSABLE_ENTITY, 'channel must be one of: ' . implode(', ', array_keys(self::CHANNEL_PREFIXES)) . ', scheduler.');

        $date = $request->filled('date') ? $request->string('date')->toString() : now()->toDateString();
        abort_unless((bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), Response::HTTP_UNPROCESSABLE_ENTITY, 'date must be YYYY-MM-DD.');

        $path = storage_path("logs/" . self::CHANNEL_PREFIXES[$channel] . "-{$date}.log");

        if (! is_file($path)) {
            return response()->json([
                'data' => [
                    'date' => $date,
                    'channel' => $channel,
                    'path' => $path,
                    'exists' => false,
                    'totalLinesInFile' => 0,
                    'matchedLines' => 0,
                    'lines' => [],
                ],
            ]);
        }

        $size = filesize($path);
        $content = $size > self::MAX_BYTES_READ
            // Tail-only for an oversized file — jump to the last MAX_BYTES_READ
            // bytes rather than loading the whole thing, at the cost of a
            // search term only matching within that tail, not the full day.
            ? $this->readTail($path, self::MAX_BYTES_READ)
            : file_get_contents($path);

        // Laravel log entries are multi-line (a stack trace follows its
        // "[timestamp] ..." header line) — splitting on the timestamp
        // marker instead of on "\n" keeps each entry (header + trace)
        // together as one logical "line" for search/count purposes,
        // matching what a human scrolling the raw file would call one
        // entry. Confirmed the real format against actual local log
        // files before writing this regex: "[2026-09-15 22:27:00] ..." —
        // a space between date and time, no literal "T" separator.
        $entries = preg_split('/(?=^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\])/m', trim((string) $content), -1, PREG_SPLIT_NO_EMPTY);
        $entries = array_map('trim', $entries);

        if ($search !== null && $search !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn(string $entry) => stripos($entry, $search) !== false
            ));
        }

        $matched = count($entries);
        $tail = array_slice($entries, -$lines);

        return response()->json([
            'data' => [
                'date' => $date,
                'channel' => $channel,
                'path' => $path,
                'exists' => true,
                'truncatedFromBytes' => $size > self::MAX_BYTES_READ ? $size : null,
                'matchedLines' => $matched,
                'returnedLines' => count($tail),
                'search' => $search,
                'lines' => $tail,
            ],
        ]);
    }

    /**
     * GET /configuration/scheduled-jobs — Added 2026-09-17, direct request:
     * "The cron schedule should be visible on the super admin end." Until
     * now the only way to see what's registered was reading Kernel.php's
     * source directly, or running `php artisan schedule:list` over SSH
     * (which nobody testing this app has). Read-only.
     *
     * The Schedule singleton (Illuminate\Console\Scheduling\Schedule) is
     * ONLY ever populated as a side effect of the Console Kernel's own
     * constructor running (App\Console\Kernel::__construct() registers an
     * Application::booted() callback that calls defineConsoleSchedule(),
     * which is what actually invokes Kernel::schedule($schedule) and fills
     * in every job below) — that constructor never runs during a normal
     * HTTP request, only for `artisan` invocations, so resolving
     * ConsoleKernel::class here first is what makes the Schedule container
     * binding exist at all in this context. Since the app is already
     * booted by the time an HTTP controller runs, Application::booted()'s
     * own "call immediately if already booted" behavior fires that
     * callback synchronously — same registration `schedule:list` gets for
     * free by virtue of being an Artisan command in the first place.
     */
    public function scheduledJobs(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        app(ConsoleKernel::class);
        $schedule = app(Schedule::class);

        $jobs = collect($schedule->events())->map(function ($event): array {
            $nextRunAt = Carbon::instance(
                (new CronExpression($event->expression))->getNextRunDate(Carbon::now()->setTimezone($event->timezone))
            );

            return [
                'command' => $event instanceof CallbackEvent ? $event->getSummaryForDisplay() : $event->command,
                'description' => isset($event->description) ? $event->description : null,
                'cronExpression' => $event->expression,
                'withoutOverlapping' => $event->withoutOverlapping,
                'nextRunAt' => $nextRunAt->toIso8601String(),
                'nextRunHuman' => $nextRunAt->diffForHumans(),
            ];
        })->values()->all();

        return response()->json([
            'data' => [
                'timezone' => (string) config('app.timezone'),
                'jobs' => $jobs,
                // The natural pairing for "is this actually running, not just
                // registered" — raw console output from every job above lands
                // here (GET /configuration/logs?channel=scheduler).
                'rawOutputLogEndpoint' => '/configuration/logs?channel=scheduler',
            ],
        ]);
    }

    /** scheduler.log has no per-entry date to filter by, so ?date= doesn't apply — tails by raw line instead of by log entry. */
    private function readFlatFile(string $path, string $channel, int $lines, ?string $search): JsonResponse
    {
        if (! is_file($path)) {
            return response()->json([
                'data' => [
                    'channel' => $channel,
                    'path' => $path,
                    'exists' => false,
                    'matchedLines' => 0,
                    'lines' => [],
                ],
            ]);
        }

        $size = filesize($path);
        $content = $size > self::MAX_BYTES_READ ? $this->readTail($path, self::MAX_BYTES_READ) : file_get_contents($path);

        $entries = array_values(array_filter(array_map('rtrim', explode("\n", trim((string) $content))), fn(string $l) => $l !== ''));

        if ($search !== null && $search !== '') {
            $entries = array_values(array_filter($entries, fn(string $entry) => stripos($entry, $search) !== false));
        }

        $matched = count($entries);
        $tail = array_slice($entries, -$lines);

        return response()->json([
            'data' => [
                'channel' => $channel,
                'path' => $path,
                'exists' => true,
                'truncatedFromBytes' => $size > self::MAX_BYTES_READ ? $size : null,
                'matchedLines' => $matched,
                'returnedLines' => count($tail),
                'search' => $search,
                'lines' => $tail,
            ],
        ]);
    }

    private function readTail(string $path, int $bytes): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }

        $size = filesize($path);
        $start = max(0, $size - $bytes);
        fseek($handle, $start);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content === false ? '' : $content;
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('super_admin'), Response::HTTP_FORBIDDEN, 'Only a super admin may view application logs.');

        return $user;
    }
}
