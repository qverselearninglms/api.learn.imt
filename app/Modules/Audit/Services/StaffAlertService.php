<?php

namespace App\Modules\Audit\Services;

use App\Models\User;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * In-app alerts to staff when something goes wrong (2026-11-19): server
 * errors, payments held for review. The same alert (same key) goes out at
 * most once per 30 minutes so a broken page does not flood the inbox, and
 * it is sent after the response so the person who hit the problem is not
 * kept waiting. Never throws.
 */
final class StaffAlertService
{
    public const THROTTLE_MINUTES = 30;

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /** @param list<string> $roles role names, e.g. ['admin', 'super_admin'] */
    public function alert(string $key, string $subject, string $body, array $roles = ['admin', 'super_admin']): void
    {
        try {
            if (! Cache::add('staff-alert:' . sha1($key), 1, now()->addMinutes(self::THROTTLE_MINUTES))) {
                return;   // already told them recently
            }
        } catch (Throwable) {
        }

        $send = function () use ($subject, $body, $roles): void {
            try {
                $ids = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                    ->join('users', 'users.id', '=', 'user_roles.user_id')
                    ->whereIn('roles.name', $roles)->whereNull('users.deleted_at')
                    ->distinct()->pluck('users.id')->all();
                foreach (User::query()->whereIn('id', $ids)->get() as $staff) {
                    try {
                        $this->notifications->send(['userId' => $staff->id, 'channel' => 'IN_APP', 'subject' => mb_substr($subject, 0, 200), 'body' => mb_substr($body, 0, 4000)], $staff);
                    } catch (Throwable $e) {
                        Log::warning('Staff alert not delivered', ['userId' => $staff->id, 'error' => $e->getMessage()]);
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Staff alert failed', ['subject' => $subject, 'error' => $e->getMessage()]);
            }
        };

        app()->runningInConsole() ? $send() : app()->terminating($send);
    }
}
