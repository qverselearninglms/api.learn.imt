<?php

// Which service answers (2026-12-09). 'groq' (the default) or any other
// value uses the OpenAI-compatible gateway with the ai.openai settings;
// 'anthropic' uses Claude through the Anthropic SDK.
$provider = env('AI_PROVIDER', 'groq');
$free = $provider !== 'anthropic';

return [
    'enabled' => env('AI_ENABLED', false),
    'provider' => $provider,
    'openai' => [
        'base_url' => env('AI_BASE_URL', 'https://api.groq.com/openai/v1'),
        'key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL', 'openai/gpt-oss-120b'),
        // Groq's free tier allows about 8K tokens a minute per model, input and output together.
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 2500),
        // json_object works on every OpenAI-compatible service; json_schema where supported.
        'json_mode' => env('AI_JSON_MODE', 'json_object'),
        // Background jobs only: waits on "429 too many requests" before giving up.
        'rate_limit_retries' => (int) env('AI_RATE_LIMIT_RETRIES', 4),
        // USD per 1M tokens, by model. Free models are not listed and cost 0.
        'prices' => [],
    ],
    // Prompt size limits: course material / help articles (characters, 0 = no
    // limit), conversation turns sent back, quiz questions per request.
    'context_chars' => (int) env('AI_CONTEXT_CHARS', $free ? 10000 : 0),
    'history_messages' => (int) env('AI_HISTORY_MESSAGES', $free ? 6 : 12),
    'quiz_batch' => (int) env('AI_QUIZ_BATCH', $free ? 5 : 10),
    'default_model' => env('AI_DEFAULT_MODEL', 'claude-opus-5-5'),
    'http_timeout' => (int) env('AI_HTTP_TIMEOUT', 120),
    'per_minute_limit' => (int) env('AI_PER_MINUTE_LIMIT', 10),
    'prices' => [
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
    ],
    'effort' => ['SUPPORT' => 'low', 'STUDY' => 'medium', 'TRANSCRIPT' => 'medium', 'QUIZ_GEN' => 'high'],
    'max_output_tokens' => ['SUPPORT' => 4000, 'STUDY' => 8000, 'TRANSCRIPT' => 16000, 'QUIZ_GEN' => 16000],
    'stt' => [
        'enabled' => env('AI_STT_ENABLED', false),
        'driver' => env('AI_STT_DRIVER', 'whisper_local'),
        'binary' => env('AI_STT_BINARY', 'whisper'),
        'model' => env('AI_STT_MODEL', 'base'),
        'language' => env('AI_STT_LANGUAGE', 'en'),
        'ffmpeg' => env('AI_FFMPEG_BINARY', 'ffmpeg'),
    ],
];
