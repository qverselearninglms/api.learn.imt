<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Admission\Services\AdmissionStageProgressService;
use Illuminate\Console\Command;

/**
 * Why an applicant sees the admission stages they see (2026-11-19).
 *   php artisan admission:explain-stages ada@example.com
 */
class ExplainAdmissionStages extends Command
{
    protected $signature = 'admission:explain-stages {email : the applicant\'s email or username}';

    protected $description = 'Show how one applicant\'s admission process stages are resolved';

    public function handle(AdmissionStageProgressService $stages): int
    {
        $key = (string) $this->argument('email');
        $user = User::query()->where('email', $key)->orWhere('username', $key)->first();
        if ($user === null) {
            $this->error("No user with email or username $key.");

            return self::FAILURE;
        }

        foreach ($stages->explainSteps($user) as $k => $v) {
            $this->line(str_pad($k, 34) . (is_array($v) ? implode(', ', $v) ?: '(none)' : var_export($v, true)));
        }
        $this->newLine();
        $this->info('What the applicant gets (GET /admission/me/stages):');
        $resolved = $stages->resolve($user);
        $this->line('current stage: ' . ($resolved['currentStageKey'] ?? '(none)'));
        foreach ($resolved['stages'] as $s) {
            $this->line(sprintf('  %-28s %-22s %-11s %s', $s['key'], $s['type'], $s['status'], $s['blockedReason'] ?? ''));
        }

        return self::SUCCESS;
    }
}
