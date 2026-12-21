<?php

namespace App\Providers;

use App\Modules\AI\Services\AiGateway;
use App\Modules\AI\Services\AnthropicAiGateway;
use App\Modules\AI\Services\SpeechToText;
use App\Modules\AI\Services\WhisperLocalSpeechToText;
use Anthropic\Client;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Client::class, function (): Client {
            return new Client(
                apiKey: (string) config('services.anthropic.key'),
                requestOptions: \Anthropic\RequestOptions::with(
                    timeout: (int) config('ai.http_timeout', 120),
                    maxRetries: 2,
                ),
            );
        });
        // AI_PROVIDER=anthropic uses Claude; anything else (default groq) the OpenAI-compatible gateway.
        $this->app->bind(AiGateway::class, fn ($app) => config('ai.provider') === 'anthropic'
            ? $app->make(AnthropicAiGateway::class)
            : $app->make(\App\Modules\AI\Services\OpenAiCompatibleGateway::class));
        $this->app->bind(SpeechToText::class, WhisperLocalSpeechToText::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
