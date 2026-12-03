<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Moodle's login page (2026-11-26). Moodle's Alternate login URL sends anyone
 * opening Moodle's login page to the portal. The super admin can remove it
 * (so Moodle's own login page works again) or set it back, through the
 * local_qverseportal Moodle plugin (moodle-plugins repository, folder
 * qverseportal); Moodle's standard web services cannot change site settings.
 *
 * The plugin also gives logout a way back to the portal that does not depend
 * on the Alternate login URL (logoutReturnPath()).
 *
 * Logout redirect (2026-11-27): auth_userkey's "Logout redirect URL" sends
 * people who log out of Moodle to the portal's sign-out page, which ends the
 * portal session too. auth_userkey only uses it for Moodle sessions opened
 * from the portal (a login key). Read from Moodle's database; set through
 * the plugin (1.2.0+).
 */
class MoodleLoginPageService
{
    public const GET_FUNCTION = 'local_qverseportal_get_login_settings';

    public const SET_FUNCTION = 'local_qverseportal_set_login_settings';

    private const RETURN_CACHE_KEY = 'moodle.qverseportal.logout-return';

    public function __construct(
        private readonly MoodleApiClient $client,
        private readonly MoodleDbReader $reader,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function show(): array
    {
        $moodle = $this->moodleUrl();
        $available = $moodle === '' ? false : $this->client->hasFunction(self::SET_FUNCTION);
        $settings = null;
        $error = null;
        if ($available === true) {
            try {
                $settings = $this->client->callPlugin(self::GET_FUNCTION, []);
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }
        $alternate = $settings['alternateloginurl'] ?? $this->readCore('alternateloginurl');

        return [
            'pluginAvailable' => $available,
            'error' => $error,
            'alternateLoginUrl' => $alternate,
            'portalSignInUrl' => isset($settings['portalsigninurl']) && $settings['portalsigninurl'] !== '' ? $settings['portalsigninurl'] : null,
            'recommendedUrl' => $this->portalSignIn(),
            ...$this->logoutRedirectStatus($settings),
            'moodleLoginUrl' => $moodle !== '' ? $moodle.'/login/index.php' : null,
            'bypassUrl' => $moodle !== '' ? $moodle.'/login/index.php?noredirect=1' : null,
        ];
    }

    /** $url null or '' removes the Alternate login URL. The portal sign-in page is saved with it. */
    public function update(?string $url, User $actor): array
    {
        abort_unless($this->client->hasFunction(self::SET_FUNCTION) === true, Response::HTTP_CONFLICT,
            'The local_qverseportal Moodle plugin is not installed, or its functions are not added to the LMS token\'s external service.');
        $before = $this->show()['alternateLoginUrl'];
        $url = trim((string) $url);
        try {
            $this->client->callPlugin(self::SET_FUNCTION, ['alternateloginurl' => $url, 'portalsigninurl' => $this->portalSignIn()]);
        } catch (RuntimeException $e) {
            abort(Response::HTTP_BAD_GATEWAY, 'Moodle did not save the setting: '.$e->getMessage());
        }
        Cache::forget(self::RETURN_CACHE_KEY);
        $this->audit->log(['userId' => $actor->id, 'action' => 'MOODLE_ALTERNATE_LOGIN_URL', 'entityType' => 'MoodleSetting', 'entityId' => 0,
            'oldValues' => ['alternateLoginUrl' => $before], 'newValues' => ['alternateLoginUrl' => $url === '' ? null : $url]]);

        return $this->show();
    }

    /**
     * auth_userkey's Logout redirect URL: whether it sends people to the
     * portal's sign-out page.
     *
     * @param  array<string, mixed>|null  $settings  the plugin's answer, when already read
     * @return array{logoutRedirectUrl: string|null, recommendedLogoutRedirectUrl: string, logoutRedirectOk: bool}
     */
    public function logoutRedirectStatus(?array $settings = null): array
    {
        $url = $settings['logoutredirecturl'] ?? null;
        if ($url === null) {
            try {
                $url = $this->reader->table('config_plugins')->where('plugin', 'auth_userkey')->where('name', 'redirecturl')->value('value');
            } catch (Throwable) {
                $url = null;
            }
        }
        $url = is_string($url) && trim($url) !== '' ? trim($url) : null;
        $recommended = $this->portalSignOut();

        return [
            'logoutRedirectUrl' => $url,
            'recommendedLogoutRedirectUrl' => $recommended,
            'logoutRedirectOk' => $url !== null && rtrim($url, '/') === rtrim($recommended, '/'),
        ];
    }

    /** $url null or '' removes auth_userkey's Logout redirect URL. The Alternate login URL is left as it is. */
    public function updateLogoutRedirect(?string $url, User $actor): array
    {
        abort_unless($this->client->hasFunction(self::SET_FUNCTION) === true, Response::HTTP_CONFLICT,
            'The local_qverseportal Moodle plugin is not installed, or its functions are not added to the LMS token\'s external service.');
        $before = $this->show();
        abort_if($before['error'] !== null || $before['alternateLoginUrl'] === null, Response::HTTP_BAD_GATEWAY,
            'Moodle\'s current login settings could not be read, so nothing was changed: '.($before['error'] ?? 'unknown error'));
        $url = trim((string) $url);
        try {
            $this->client->callPlugin(self::SET_FUNCTION, [
                'alternateloginurl' => $before['alternateLoginUrl'],
                'portalsigninurl' => $this->portalSignIn(),
                'logoutredirecturl' => $url,
            ]);
        } catch (RuntimeException $e) {
            $hint = str_contains(strtolower($e->getMessage()), 'invalid parameter') ? ' Update the local_qverseportal plugin to version 1.2.0 or later.' : '';
            abort(Response::HTTP_BAD_GATEWAY, 'Moodle did not save the setting: '.$e->getMessage().$hint);
        }
        $this->audit->log(['userId' => $actor->id, 'action' => 'MOODLE_LOGOUT_REDIRECT_URL', 'entityType' => 'MoodleSetting', 'entityId' => 0,
            'oldValues' => ['logoutRedirectUrl' => $before['logoutRedirectUrl']], 'newValues' => ['logoutRedirectUrl' => $url === '' ? null : $url]]);

        return $this->show();
    }

    /**
     * Where auth_userkey's logout returns to. It must be a Moodle address
     * (PARAM_LOCALURL). With the plugin's portal sign-in page saved, its
     * return.php forwards to the portal; otherwise Moodle's login page, which
     * the Alternate login URL (when set) passes on to the portal.
     */
    public function logoutReturnPath(): string
    {
        try {
            return Cache::remember(self::RETURN_CACHE_KEY, 600, function () {
                $saved = $this->reader->table('config_plugins')->where('plugin', 'local_qverseportal')->where('name', 'portalsigninurl')->value('value');

                return is_string($saved) && trim($saved) !== '' ? '/local/qverseportal/return.php' : '/login/index.php';
            });
        } catch (Throwable) {
            return '/login/index.php';
        }
    }

    private function readCore(string $name): ?string
    {
        try {
            $value = $this->reader->table('config')->where('name', $name)->value('value');

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function moodleUrl(): string
    {
        return rtrim((string) config('moodle.base_url'), '/');
    }

    private function portalSignOut(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/auth/signout';
    }

    private function portalSignIn(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/auth/signin';
    }
}
