<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\AI\Services\AiCall;
use App\Modules\AI\Services\AiGateway;
use Illuminate\Console\Command;

/**
 * One short request to the configured AI provider (2026-12-09), the same as
 * the super admin's "Test AI connection" button. Logged in ai_requests as
 * ADMIN_TEST against the first super admin. Shows no key.
 */
final class AiTestConnection extends Command
{
    protected $signature = 'ai:test-connection';
    protected $description = 'Send one short test request to the configured AI provider';

    public function handle(AiGateway $gateway): int
    {
        $anthropic = config('ai.provider') === 'anthropic';
        $this->line('Provider: '.config('ai.provider').' · model: '.($anthropic ? config('ai.default_model') : config('ai.openai.model')).($anthropic ? '' : ' · '.config('ai.openai.base_url')));
        $this->line('AI_ENABLED: '.(config('ai.enabled') ? 'yes' : 'NO').' · key set: '.(($anthropic ? config('services.anthropic.key') : config('ai.openai.key')) ? 'yes' : 'NO'));
        $admin = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->orderBy('id')->first();
        if (!$admin) {
            $this->error('No super admin user exists to log the test against.');

            return self::FAILURE;
        }
        $started = microtime(true);
        $result = $gateway->run(new AiCall('ADMIN_TEST', $admin, [['role' => 'user', 'content' => 'Reply with the exact words: AI connection successful.']], 'This is a short administrator connection test. Do not include student data.'));
        $this->line('Status: '.$result->status.' · '.(int) ((microtime(true) - $started) * 1000).' ms · tokens in/out: '.($result->usage['input_tokens'] ?? 0).'/'.($result->usage['output_tokens'] ?? 0));
        $this->line('Reply: '.($result->message ?: $result->text));

        return $result->status === 'OK' ? self::SUCCESS : self::FAILURE;
    }
}
