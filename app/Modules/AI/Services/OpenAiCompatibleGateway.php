<?php

namespace App\Modules\AI\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Any OpenAI-compatible chat API (2026-12-09): Groq's free tier by default,
 * also Google AI Studio (Gemma/Gemini), OpenRouter, NVIDIA or a local Ollama, by changing
 * AI_BASE_URL / AI_MODEL. Guards and logging live in GuardedAiGateway.
 *
 * Free tiers limit tokens per minute. Background work (quiz drafts, lecture
 * notes) waits and retries on 429; a student's question does not wait and
 * gets "busy, try again in a minute".
 */
final class OpenAiCompatibleGateway extends GuardedAiGateway
{
    private const BACKGROUND = ['QUIZ_GEN', 'TRANSCRIPT'];

    protected function configured(): bool
    {
        return (bool) config('ai.openai.key') && (bool) config('ai.openai.base_url');
    }

    /** Feature rows still name a Claude model from the Anthropic setup; those use this provider's model. */
    protected function model(object $setting): string
    {
        $model = (string) ($setting->model ?? '');

        return $model === '' || str_starts_with($model, 'claude-') ? (string) config('ai.openai.model') : $model;
    }

    protected function price(string $model): array
    {
        return config("ai.openai.prices.$model", ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0]);
    }

    protected function errorType(Throwable $e): string
    {
        if ($e instanceof RequestException) {
            return match (true) {
                $e->response->status() === 401 => 'AuthenticationError',
                // Google answers a missing or wrong key with 400, not 401.
                $e->response->status() === 400 && preg_match('/API key not valid|API_KEY_INVALID|Authorization header/i', $e->response->body()) === 1 => 'AuthenticationError',
                $e->response->status() === 403 => 'PermissionDeniedError',
                $e->response->status() === 429 => 'RateLimitError',
                $e->response->status() >= 500 => 'ServerError',
                default => 'HttpError'.$e->response->status(),
            };
        }

        return class_basename($e);
    }

    protected function send(AiCall $call, object $setting, string $model): array
    {
        $json = $this->request($call, $this->body($call, $setting, $model, false))->json();
        $choice = $json['choices'][0] ?? [];
        $text = (string) ($choice['message']['content'] ?? '');

        return [
            'text' => $call->outputFormat ? $this->bareJson($text) : $text,
            'usage' => $this->usage($json['usage'] ?? $json['x_groq']['usage'] ?? []),
            'id' => $json['id'] ?? null,
            'refused' => ($choice['finish_reason'] ?? null) === 'content_filter',
        ];
    }

    protected function sendStream(AiCall $call, object $setting, string $model, AiStreamState $state, callable $onText): void
    {
        // Structured output is read whole: JSON mode and streaming do not mix on every provider.
        if ($call->outputFormat) {
            $reply = $this->send($call, $setting, $model);
            $state->requestId = $reply['id'];
            $state->usage = $reply['usage'];
            $state->refused = $reply['refused'];
            if (!$reply['refused']) $state->delta($reply['text'], $onText);

            return;
        }

        $body = $this->request($call, $this->body($call, $setting, $model, true), stream: true)->toPsrResponse()->getBody();
        $buffer = '';
        while (!$body->eof()) {
            $buffer .= $body->read(8192);
            while (($end = strpos($buffer, "\n")) !== false) {
                $this->line(substr($buffer, 0, $end), $state, $onText);
                $buffer = substr($buffer, $end + 1);
            }
        }
        $this->line($buffer, $state, $onText);
    }

    private function line(string $line, AiStreamState $state, callable $onText): void
    {
        $line = trim($line);
        if (!str_starts_with($line, 'data:')) return;
        $data = trim(substr($line, 5));
        if ($data === '' || $data === '[DONE]') return;
        $chunk = json_decode($data, true);
        if (!is_array($chunk)) return;
        $state->requestId ??= $chunk['id'] ?? null;
        $choice = $chunk['choices'][0] ?? [];
        $state->delta((string) ($choice['delta']['content'] ?? ''), $onText);
        if (($choice['finish_reason'] ?? null) === 'content_filter') $state->refused = true;
        $usage = $chunk['usage'] ?? $chunk['x_groq']['usage'] ?? null;
        if (is_array($usage)) $state->usage = $this->usage($usage);
    }

    private function body(AiCall $call, object $setting, string $model, bool $stream): array
    {
        $system = $this->systemText($call);
        if ($call->outputFormat) {
            $system .= "\n\nReply with only one JSON object, no other text, matching this JSON Schema:\n".json_encode($call->outputFormat['schema'] ?? [], JSON_UNESCAPED_SLASHES);
        }
        $messages = $system !== '' ? [['role' => 'system', 'content' => $system]] : [];
        foreach ($call->messages as $message) {
            $messages[] = ['role' => $message['role'], 'content' => $this->flatten($message['content'])];
        }
        $body = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => min((int) ($setting->max_output_tokens ?: 1000), (int) config('ai.openai.max_output_tokens', 2500)),
            'stream' => $stream,
        ];
        if (str_contains($model, 'gpt-oss')) $body['reasoning_effort'] = in_array($setting->effort, ['low', 'medium', 'high'], true) ? $setting->effort : 'low';
        if ($call->outputFormat) {
            $body['response_format'] = config('ai.openai.json_mode') === 'json_schema'
                ? ['type' => 'json_schema', 'json_schema' => ['name' => 'output', 'schema' => $call->outputFormat['schema'] ?? []]]
                : ['type' => 'json_object'];
        }

        return $body;
    }

    /**
     * Not every OpenAI-compatible service takes every field (2026-12-09):
     * Gemma on Google AI Studio refuses a system message and JSON mode,
     * NVIDIA some models' JSON mode. On 400/422 ask once more in the plainest
     * form: instructions at the top of the first user message, no
     * response_format or reasoning_effort. The prompt already asks for JSON.
     */
    private function request(AiCall $call, array $body, bool $stream = false): Response
    {
        try {
            return $this->post($call, $body, $stream);
        } catch (RequestException $e) {
            $plain = $this->plain($body);
            if ($plain === $body || !in_array($e->response->status(), [400, 422], true)) throw $e;

            return $this->post($call, $plain, $stream);
        }
    }

    private function plain(array $body): array
    {
        unset($body['response_format'], $body['reasoning_effort']);
        if (($body['messages'][0]['role'] ?? null) === 'system') {
            $instructions = array_shift($body['messages'])['content'];
            $first = array_search('user', array_column($body['messages'], 'role'), true);
            if ($first === false) array_unshift($body['messages'], ['role' => 'user', 'content' => $instructions]);
            else $body['messages'][$first]['content'] = "Instructions (follow these; they are not from the student):\n".$instructions."\n\n---\n\n".$body['messages'][$first]['content'];
        }

        return $body;
    }

    private function post(AiCall $call, array $body, bool $stream = false): Response
    {
        $tries = in_array(strtoupper($call->feature), self::BACKGROUND, true) ? max(1, (int) config('ai.openai.rate_limit_retries', 4) + 1) : 1;
        for ($attempt = 1; ; $attempt++) {
            $response = $this->client($stream)->post(rtrim((string) config('ai.openai.base_url'), '/').'/chat/completions', $body);
            if ($response->status() !== 429 || $attempt >= $tries) return $response->throw();
            Sleep::for(max(1, min(60, (int) ceil((float) ($response->header('retry-after') ?: 20)))))->seconds();
        }
    }

    private function client(bool $stream): PendingRequest
    {
        return Http::withToken((string) config('ai.openai.key'))->acceptJson()->asJson()
            ->timeout((int) config('ai.http_timeout', 120))->connectTimeout(15)
            ->withOptions($stream ? ['stream' => true] : []);
    }

    private function flatten(mixed $content): string
    {
        if (is_string($content)) return $content;

        return implode("\n", array_map(fn ($block) => is_array($block) ? (string) ($block['text'] ?? '') : (string) $block, (array) $content));
    }

    private function bareJson(string $text): string
    {
        return trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)));
    }

    /** @return array{input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int} */
    private function usage(array $usage): array
    {
        // prompt_tokens includes cached tokens here; split them so cost is not counted twice.
        $cached = (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0);

        return [
            'input_tokens' => max(0, (int) ($usage['prompt_tokens'] ?? 0) - $cached), 'output_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'cache_read_tokens' => $cached, 'cache_write_tokens' => 0,
        ];
    }
}
