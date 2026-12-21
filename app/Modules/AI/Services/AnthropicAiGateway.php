<?php

namespace App\Modules\AI\Services;

use Anthropic\Client;
use Throwable;

/** Claude through the Anthropic SDK (2026-12-07); guards and logging live in GuardedAiGateway. */
final class AnthropicAiGateway extends GuardedAiGateway
{
    public function __construct(private readonly Client $client, AiCourseAccess $courseAccess)
    {
        parent::__construct($courseAccess);
    }

    protected function configured(): bool
    {
        return (bool) config('services.anthropic.key');
    }

    protected function model(object $setting): string
    {
        return (string) ($setting->model ?: config('ai.default_model'));
    }

    protected function price(string $model): array
    {
        return config("ai.prices.$model", config('ai.prices.claude-opus-5-5'));
    }

    protected function errorType(Throwable $e): string
    {
        return class_basename($e);
    }

    protected function send(AiCall $call, object $setting, string $model): array
    {
        $response = $this->client->messages->create(...$this->params($call, $setting, $model));
        $usage = $response->usage ?? null;

        return [
            'text' => collect($response->content ?? [])->filter(fn ($block) => ($block->type ?? '') === 'text')->map(fn ($block) => $block->text)->implode(''),
            'usage' => [
                'input_tokens' => (int) ($usage->inputTokens ?? 0), 'output_tokens' => (int) ($usage->outputTokens ?? 0),
                'cache_read_tokens' => (int) ($usage->cacheReadInputTokens ?? 0), 'cache_write_tokens' => (int) ($usage->cacheCreationInputTokens ?? 0),
            ],
            'id' => $response->id ?? null,
            'refused' => ($response->stopReason ?? null) === 'refusal',
        ];
    }

    protected function sendStream(AiCall $call, object $setting, string $model, AiStreamState $state, callable $onText): void
    {
        foreach ($this->client->messages->createStream(...$this->params($call, $setting, $model)) as $event) {
            $type = $event->type ?? '';
            if ($type === 'message_start') {
                $state->requestId = $event->message->id ?? null;
                $initial = $event->message->usage ?? null;
                $state->usage['input_tokens'] = (int) ($initial->inputTokens ?? 0);
                $state->usage['cache_read_tokens'] = (int) ($initial->cacheReadInputTokens ?? 0);
                $state->usage['cache_write_tokens'] = (int) ($initial->cacheCreationInputTokens ?? 0);
            } elseif ($type === 'content_block_delta' && ($event->delta->type ?? '') === 'text_delta') {
                $state->delta((string) $event->delta->text, $onText);
            } elseif ($type === 'message_delta') {
                $state->refused = ($event->delta->stopReason ?? null) === 'refusal';
                $state->usage['output_tokens'] = (int) ($event->usage->outputTokens ?? 0);
                $state->usage['cache_read_tokens'] = (int) ($event->usage->cacheReadInputTokens ?? $state->usage['cache_read_tokens']);
                $state->usage['cache_write_tokens'] = (int) ($event->usage->cacheCreationInputTokens ?? $state->usage['cache_write_tokens']);
            }
        }
    }

    /**
     * The system prompt goes first and is cached (2026-12-09): help articles
     * and course material repeat on every turn, so later questions read them
     * from the cache. A block list is sent as given; the caller marks it.
     */
    private function params(AiCall $call, object $setting, string $model): array
    {
        $params = [
            'model' => $model,
            'maxTokens' => (int) $setting->max_output_tokens,
            'messages' => $call->messages,
            'outputConfig' => ['effort' => $setting->effort ?: 'medium'],
        ];
        if (is_array($call->system) && $call->system !== []) $params['system'] = $call->system;
        elseif (is_string($call->system) && $call->system !== '') $params['system'] = [['type' => 'text', 'text' => $call->system, 'cacheControl' => ['type' => 'ephemeral']]];
        if ($call->outputFormat) $params['outputConfig']['format'] = $call->outputFormat;

        return $params;
    }
}
