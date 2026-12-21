<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Send deduplicated AI budget, quality, key and queue alerts to super admins (2026-12-08). */
final class AiCheckAlerts extends Command
{
    protected $signature = 'ai:check-alerts';
    protected $description = 'Check AI spend, error, refusal, key, and queue thresholds';

    public function handle(NotificationService $notifications): int
    {
        if (!Schema::hasTable('ai_alert_dispatches')) return self::SUCCESS;
        $month = now()->format('Y-m');
        foreach (DB::table('ai_feature_settings')->get() as $feature) {
            $budget = (int) $feature->monthly_budget_usd_micros;
            if ($budget < 1) continue;
            $spent = (int) DB::table('ai_requests')->where('feature', $feature->feature)->whereBetween('created_at', [now()->startOfMonth(), now()])->sum('cost_usd_micros');
            foreach ([['threshold' => (int) $feature->alert_threshold_pct, 'label' => 'budget-threshold'], ['threshold' => 100, 'label' => 'budget-limit']] as $level) {
                if ($spent >= (int) ceil($budget * $level['threshold'] / 100)) $this->notifyOnce($notifications, $level['label'].':'.$feature->feature.':'.$month, 'AI budget alert', $feature->feature.' has used '.number_format($spent / $budget * 100, 0).'% of its monthly USD budget.');
            }
        }
        $window = now()->subMinutes(15);
        $recent = DB::table('ai_requests')->where('created_at', '>=', $window);
        $calls = (clone $recent)->count(); $errors = (clone $recent)->where('status', 'ERROR')->count();
        if ($calls >= 20 && $errors / $calls > .10) $this->notifyOnce($notifications, 'error-spike:'.now()->format('Y-m-d-H-i'), 'AI error spike', $errors.' of '.$calls.' AI requests failed in the last 15 minutes.');
        $dailyCalls = DB::table('ai_requests')->where('created_at', '>=', now()->startOfDay())->count();
        $refusals = DB::table('ai_requests')->where('created_at', '>=', now()->startOfDay())->where('status', 'REFUSAL')->count();
        if ($dailyCalls >= 20 && $refusals / $dailyCalls > .05) $this->notifyOnce($notifications, 'refusal-spike:'.now()->format('Y-m-d'), 'AI refusal spike', $refusals.' of '.$dailyCalls.' AI requests were refused today.');
        $keyErrors = DB::table('ai_requests')->where('created_at', '>=', now()->subMinutes(5))->whereIn('error_type', ['AuthenticationError', 'PermissionDeniedError'])->count();
        if ($keyErrors > 0) {
            DB::table('ai_global_settings')->update(['kill_switch' => true, 'updated_at' => now()]);
            $this->notifyOnce($notifications, 'key-problem:'.$month, 'AI paused: API key problem', 'Authentication or permission errors were returned by the AI service. The global AI kill switch was turned on.');
        }
        $failed = DB::table('ai_jobs')->where('status', 'FAILED')->where('attempts', '>=', 3)->where('updated_at', '>=', now()->subMinutes(5))->get(['id', 'type']);
        foreach ($failed as $job) $this->notifyOnce($notifications, 'job-failed:'.$job->id, 'AI job failed', 'AI job #'.$job->id.' ('.$job->type.') failed after three attempts. Review it in Configurations → AI.');
        $heartbeat = DB::table('ai_worker_heartbeats')->where('worker', 'database-ai')->value('last_seen_at');
        if (!$heartbeat || now()->diffInMinutes($heartbeat) > 5) $this->notifyOnce($notifications, 'queue-down:'.now()->format('Y-m-d'), 'AI queue worker may be down', 'No database AI queue heartbeat was seen within five minutes. Check the deployment cron and worker log.');
        foreach (DB::table('ai_recordings')->whereNotIn('status', ['PUBLISHED', 'FAILED'])->where('updated_at', '<', now()->subHours(2))->get(['id']) as $recording) {
            $this->notifyOnce($notifications, 'recording-stuck:'.$recording->id, 'Lecture transcription is stuck', 'Recording #'.$recording->id.' has not changed status for more than two hours. Check the job and retry after correcting the cause.');
        }
        return self::SUCCESS;
    }

    private function notifyOnce(NotificationService $notifications, string $key, string $subject, string $body): void
    {
        if (DB::table('ai_alert_dispatches')->insertOrIgnore(['alert_key' => $key, 'created_at' => now()]) === 0) return;
        foreach (User::query()->whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->get() as $admin) {
            try { $notifications->send(['userId' => $admin->id, 'channel' => 'IN_APP', 'subject' => $subject, 'body' => $body], $admin); }
            catch (\Throwable $error) { report($error); }
        }
    }
}
