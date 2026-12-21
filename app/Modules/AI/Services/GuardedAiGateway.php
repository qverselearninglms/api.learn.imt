<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Guards, usage logging and cost for every AI provider (2026-12-09).
 * Providers only send the request; switch, role, course, pilot, daily
 * limit and budget checks are the same whichever model answers.
 */
abstract class GuardedAiGateway implements AiGateway
{
    protected const REFUSAL = 'I can’t help with that request. Please rephrase it or ask a staff member for help.';

    public function __construct(protected readonly AiCourseAccess $courseAccess) {}

    /** The provider has the key (and address) it needs. */
    abstract protected function configured(): bool;

    abstract protected function model(object $setting): string;

    /** @return array{input: float, output: float, cache_read: float, cache_write: float} USD per 1M tokens */
    abstract protected function price(string $model): array;

    /** @return array{text: string, usage: array<string, int>, id: ?string, refused: bool} */
    abstract protected function send(AiCall $call, object $setting, string $model): array;

    /** Stream into $state, calling $state->delta() for each piece of text. */
    abstract protected function sendStream(AiCall $call, object $setting, string $model, AiStreamState $state, callable $onText): void;

    /** A short error name for ai_requests.error_type; AuthenticationError and PermissionDeniedError trip the kill switch. */
    abstract protected function errorType(Throwable $e): string;

    public function run(AiCall $call): AiResult
    {
        [$status, $setting] = $this->guard($call);
        if ($status) return $this->log($call, $status, message: $this->friendly($status));

        $model = $this->model($setting);
        $started = microtime(true);
        try {
            $reply = $this->send($call, $setting, $model);
            $usage = $reply['usage'] + ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0];
            $refused = $reply['refused'];
            $row = $this->writeLog($call, $refused ? 'REFUSAL' : 'OK', $usage, $this->cost($usage, $model), $this->ms($started), $reply['id'], $refused ? 'safety' : null, null, $model, $setting->effort);

            return new AiResult($refused ? '' : $reply['text'], $refused ? 'REFUSAL' : 'OK', $row, $refused ? self::REFUSAL : null, $usage);
        } catch (Throwable $e) {
            $kind = $this->errorType($e);
            Log::warning('AI request failed', ['type' => $kind, 'feature' => strtoupper($call->feature)]);
            $row = $this->writeLog($call, 'ERROR', [], 0, $this->ms($started), null, null, $kind, $model, $setting->effort);

            return new AiResult('', 'ERROR', $row, $this->errorMessage($kind, 'The assistant could not respond just now. Please try again shortly.'));
        }
    }

    public function stream(AiCall $call, callable $onText): AiResult
    {
        [$status, $setting] = $this->guard($call);
        if ($status) {
            $blocked = $this->log($call, $status, message: $this->friendly($status));
            $onText($blocked->message ?? '');

            return $blocked;
        }

        $model = $this->model($setting);
        $state = new AiStreamState(microtime(true));
        try {
            $this->sendStream($call, $setting, $model, $state, $onText);
            $row = $this->writeLog($call, $state->refused ? 'REFUSAL' : 'OK', $state->usage, $this->cost($state->usage, $model), $this->ms($state->started), $state->requestId, $state->refused ? 'safety' : null, null, $model, $setting->effort, $state->ttftMs);
            if ($state->refused) {
                $onText(self::REFUSAL);

                return new AiResult('', 'REFUSAL', $row, self::REFUSAL, $state->usage);
            }

            return new AiResult($state->text, 'OK', $row, null, $state->usage);
        } catch (Throwable $e) {
            $kind = $this->errorType($e);
            Log::warning('AI stream failed', ['type' => $kind, 'feature' => strtoupper($call->feature)]);
            $row = $this->writeLog($call, 'ERROR', $state->usage, 0, $this->ms($state->started), $state->requestId, null, $kind, $model, $setting->effort, $state->ttftMs);

            return new AiResult($state->text, 'ERROR', $row, $this->errorMessage($kind, 'The assistant connection ended. Please reload this conversation to see the saved response.'));
        }
    }

    /**
     * Every check before a call. ADMIN_TEST is the super admin's connection
     * test: it needs only AI_ENABLED and the provider key, so the connection
     * can be proven before any feature is switched on.
     *
     * @return array{0: ?string, 1: object}
     */
    protected function guard(AiCall $call): array
    {
        $feature = strtoupper($call->feature);
        if ($feature === 'ADMIN_TEST') {
            $setting = (object) ['model' => config('ai.default_model'), 'effort' => 'low', 'max_output_tokens' => 1000];

            return [config('ai.enabled') && $this->configured() ? null : 'BLOCKED_DISABLED', $setting];
        }
        $setting = DB::table('ai_feature_settings')->where('feature', $feature)->first();
        $global = DB::table('ai_global_settings')->first();
        $status = null;
        if (!config('ai.enabled') || !$this->configured() || !$global || $global->kill_switch || !$setting || !$setting->enabled) $status = 'BLOCKED_DISABLED';
        elseif (!$this->featureRoleAllowed($feature, $call->user)) $status = 'BLOCKED_ROLE';
        elseif (!$this->roleAllowed($call->user, $global->allowed_roles ?? null)) $status = 'BLOCKED_ROLE';
        elseif (in_array($feature, ['STUDY', 'QUIZ_GEN', 'TRANSCRIPT'], true) && ($call->courseOfferingId === null || !$this->courseAccess->allows($call->user, $call->courseOfferingId))) $status = 'BLOCKED_COURSE';
        elseif (is_array($scope = $global->pilot_scope ? json_decode($global->pilot_scope, true) : null) && !$this->inPilot($scope, $call)) $status = 'BLOCKED_PILOT';
        elseif (DB::table('ai_requests')->where('feature', $feature)->where('user_id', $call->user->id)->where('status', 'OK')->whereDate('created_at', now()->toDateString())->count() >= (int) $setting->daily_user_limit) $status = 'BLOCKED_LIMIT';
        elseif ((int) $setting->monthly_budget_usd_micros === 0) $status = 'BLOCKED_BUDGET';
        elseif ($setting->hard_stop && DB::table('ai_requests')->where('feature', $feature)->whereBetween('created_at', [now()->startOfMonth(), now()])->sum('cost_usd_micros') >= (int) $setting->monthly_budget_usd_micros) $status = 'BLOCKED_BUDGET';

        return [$status, $setting ?? (object) ['model' => config('ai.default_model'), 'effort' => 'medium', 'max_output_tokens' => 1000]];
    }

    /** System blocks joined into one text, for providers without block lists. */
    protected function systemText(AiCall $call): string
    {
        if (is_string($call->system)) return $call->system;

        return implode("\n\n", array_map(fn ($block) => (string) ($block['text'] ?? ''), $call->system));
    }

    protected function cost(array $usage, string $model): int
    {
        $price = $this->price($model);
        $usd = (($usage['input_tokens'] ?? 0) * $price['input'] + ($usage['output_tokens'] ?? 0) * $price['output']
            + ($usage['cache_read_tokens'] ?? 0) * $price['cache_read'] + ($usage['cache_write_tokens'] ?? 0) * $price['cache_write']) / 1_000_000;

        return (int) round(max(0, $usd) * 1_000_000);
    }

    private function errorMessage(string $kind, string $default): string
    {
        return $kind === 'RateLimitError' ? 'The assistant is busy right now. Please try again in a minute.' : $default;
    }

    private function ms(float $started): int
    {
        return (int) ((microtime(true) - $started) * 1000);
    }

    private function roleAllowed(User $user, ?string $json): bool
    {
        if (!$json) return true;
        $allowed = json_decode($json, true);
        if (!is_array($allowed) || !$allowed) return true;
        $user->loadMissing('roles');

        return $user->roles->contains(fn ($role) => in_array(strtolower($role->name), array_map('strtolower', $allowed), true));
    }

    private function featureRoleAllowed(string $feature, User $user): bool
    {
        $user->loadMissing('roles');
        $roles = $user->roles->pluck('name')->map(fn ($role) => strtolower($role));

        return match ($feature) {
            'SUPPORT' => $roles->contains(fn ($role) => in_array($role, ['student', 'applicant', 'super_admin'], true)),
            'STUDY', 'TRANSCRIPT' => $roles->contains(fn ($role) => in_array($role, ['student', 'tutor', 'super_admin'], true)),
            'QUIZ_GEN' => $roles->contains(fn ($role) => in_array($role, ['tutor', 'admin', 'super_admin'], true)),
            default => false,
        };
    }

    private function inPilot(array $scope, AiCall $call): bool
    {
        if (empty($scope)) return true;

        return $call->courseOfferingId !== null && in_array($call->courseOfferingId, array_map('intval', $scope['courses'] ?? []), true);
    }

    private function log(AiCall $call, string $status, ?string $message = null): AiResult
    {
        return new AiResult('', $status, $this->writeLog($call, $status), $message);
    }

    private function writeLog(AiCall $call, string $status, array $usage = [], int $cost = 0, ?int $latency = null, ?string $requestId = null, ?string $refusal = null, ?string $error = null, ?string $model = null, ?string $effort = null, ?int $ttftMs = null): int
    {
        $call->user->loadMissing('roles');

        return (int) DB::table('ai_requests')->insertGetId([
            'feature' => strtoupper($call->feature), 'user_id' => $call->user->id,
            'role' => $call->user->roles->first()?->name, 'course_offering_id' => $call->courseOfferingId,
            'conversation_id' => $call->conversationId, 'model' => $model, 'effort' => $effort,
            'input_tokens' => $usage['input_tokens'] ?? 0, 'output_tokens' => $usage['output_tokens'] ?? 0,
            'cache_read_tokens' => $usage['cache_read_tokens'] ?? 0, 'cache_write_tokens' => $usage['cache_write_tokens'] ?? 0,
            'cost_usd_micros' => $cost, 'latency_ms' => $latency, 'ttft_ms' => $ttftMs, 'status' => $status,
            'error_type' => $error, 'refusal_category' => $refusal, 'anthropic_request_id' => $requestId, 'created_at' => now(),
        ]);
    }

    private function friendly(string $status): string
    {
        return match ($status) {
            'BLOCKED_COURSE' => 'You are not enrolled in or assigned to this course. Choose one of your courses or ask your tutor for help.',
            'BLOCKED_PILOT' => 'This feature is not available for your course yet. Contact your tutor or support for help.',
            'BLOCKED_ROLE' => 'This feature is not available for your account. Contact support if you think this is a mistake.',
            'BLOCKED_LIMIT' => 'You have reached today’s question limit. Please try again tomorrow.',
            'BLOCKED_BUDGET' => 'AI responses are temporarily unavailable. Please contact support for help.',
            default => 'This assistant is switched off for now. Please use the usual support channels.',
        };
    }
}
