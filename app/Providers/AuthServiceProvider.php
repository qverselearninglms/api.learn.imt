<?php

namespace App\Providers;

use App\Models\User;
use App\Modules\Auth\Services\AuthTokenService;
use App\Modules\Auth\Services\JwtService;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        //
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        // Stateless JWT guard backing the `api` guard (config/auth.php). Replaces
        // Sanctum: access tokens are self-contained signed JWTs (see JwtService),
        // not DB-backed opaque tokens, per auth_workflow.md.
        Auth::viaRequest('jwt', function (Request $request) {
            $token = $request->bearerToken();

            if ($token === null) {
                return null;
            }

            try {
                $claims = app(JwtService::class)->decode($token);
            } catch (RuntimeException) {
                return null;
            }

            // Checked in addition to exp: logout revokes this jti immediately
            // (AuthTokenService::revokeAccessToken()) rather than waiting out the TTL.
            if (isset($claims['jti']) && app(AuthTokenService::class)->isAccessTokenRevoked($claims['jti'])) {
                return null;
            }

            /** @var User|null $user */
            $user = User::query()->find($claims['sub'] ?? null);

            return $user instanceof User && $user->is_active ? $user : null;
        });
    }
}
