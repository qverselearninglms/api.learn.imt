<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // 240/min per signed-in user (was 60, 2026-11-18): one dashboard or
            // application-form page fires a dozen queries, and a few clicks hit
            // 429, leaving the form without its steps and the page half-loaded.
            // Anonymous callers: 120 per IP (a school network shares one IP).
            // The JWT ("api") guard, not $request->user(): the default guard is
            // the session guard, so every API caller looked anonymous and all
            // of them behind one network IP shared a single 60/min allowance.
            try {
                $user = auth('api')->user();
            } catch (\Throwable) {
                $user = null;
            }

            return $user
                ? Limit::perMinute((int) config('app.api_rate_per_minute', 240))->by('u|' . $user->getAuthIdentifier())
                : Limit::perMinute(120)->by('ip|' . $request->ip());
        });

        // Payment gateway webhooks and the payer's return from checkout
        // (2026-11-16): public routes with their own limits per IP instead of
        // the 60/min API limit - a busy payment day sends Credo's webhooks
        // from a handful of IPs, and a 429 there only delays them (Credo retries).
        RateLimiter::for('payment-webhooks', fn (Request $request) => Limit::perMinute((int) config('payments.webhook_rate_per_minute', 300))->by('wh|'.$request->ip()));
        RateLimiter::for('payment-callback', fn (Request $request) => Limit::perMinute((int) config('payments.callback_rate_per_minute', 30))->by('cb|'.$request->ip()));

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
