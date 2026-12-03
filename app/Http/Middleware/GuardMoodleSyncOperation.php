<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * BACKEND_DEVIATIONS B3(f) — 409 SYNC_IN_PROGRESS for a pull / reconcile-preview / reconcile-apply
 * on a Moodle-sync module that another such operation (or a Reset's deferred re-pull) is
 * already running on. One lock key per module — `moodle-sync-op:{module}` — shared with
 * MoodleReconcileService::reset(), acquired atomically (Cache::add) for the request's
 * lifetime and released after the response is sent; a 10-minute TTL frees it if a worker dies.
 *
 * Usage: `moodle.sync.lock` (module read from the URL: /moodle-sync/{module}/…) or
 * `moodle.sync.lock:assessments` for routes that don't carry it. Only POSTs whose path
 * contains /pull, /sync, /reconcile or /auto-map are guarded (categories/auto-map shares the
 * `categories` lock, so it can't run alongside a category pull or reconcile); everything else passes straight through.
 */
class GuardMoodleSyncOperation
{
    public const TTL_MINUTES = 10;

    public static function key(string $module): string
    {
        return "moodle-sync-op:{$module}";
    }

    public function handle(Request $request, Closure $next, ?string $module = null): Response
    {
        $module ??= $request->segment(4);

        if (! $request->isMethod('POST') || $module === null || ! preg_match('#/(pull|sync|reconcile|auto-map)#', $request->getPathInfo())) {
            return $next($request);
        }

        $key = self::key($module);
        if (! Cache::add($key, true, now()->addMinutes(self::TTL_MINUTES))) {
            return response()->json(['message' => "SYNC_IN_PROGRESS: another {$module} sync operation is already running.", 'code' => 'SYNC_IN_PROGRESS'], 409);
        }

        $request->attributes->set('moodle_sync_lock', $key);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (($key = $request->attributes->get('moodle_sync_lock')) !== null) {
            Cache::forget($key);
        }
    }
}
