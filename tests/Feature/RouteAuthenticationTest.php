<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression guard: every /api/v1 route must sit behind auth:api unless it is on the explicit public list.
 * (A chained ->middleware() once silently replaced auth:api on all of /moodle-sync and /assessments.)
 */
class RouteAuthenticationTest extends TestCase
{
    private const PUBLIC_URIS = [
        'api/v1/auth/login', 'api/v1/auth/refresh', 'api/v1/auth/register', 'api/v1/auth/forgot-password', 'api/v1/auth/reset-password',
        'api/v1/fees/payments/webhook', 'api/v1/fees/payments/webhook/{gatewayId}', 'api/v1/fees/payments/callback/{reference}',
        'api/v1/admissions/applications/track/{applicationNumber}', 'api/v1/content/announcements',
        'api/v1/catalogue/faculties',
    ];

    public function test_every_api_route_is_authenticated_unless_explicitly_public(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/') || in_array($uri, self::PUBLIC_URIS, true)) {
                continue;
            }
            if (! collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth:api'))) {
                $open[] = implode('|', $route->methods()).' '.$uri;
            }
        }

        $this->assertSame([], $open, "Routes missing auth:api:\n".implode("\n", array_slice($open, 0, 30)));
    }

    public function test_moodle_sync_routes_reject_anonymous_requests_with_401(): void
    {
        $this->getJson('/api/v1/moodle-sync/categories')->assertUnauthorized();
        $this->getJson('/api/v1/assessments')->assertUnauthorized();
        $this->postJson('/api/v1/moodle-sync/courses/pull')->assertUnauthorized();
    }
}
