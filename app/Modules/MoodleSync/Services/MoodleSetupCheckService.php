<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\MoodleSync\MoodleSyncEnrollment;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Moodle setup check (2026-11-25): what the portal needs from Moodle, checked
 * against Moodle itself, each with how to fix it. Found live: every student
 * enrolment failed with "You don't have the permission to assign this role
 * (5) to this user" because the web-service account could not assign the
 * Student role, and nothing in the portal said so.
 *
 * Reads Moodle's database (read only) and asks its web service who the
 * token belongs to. Changes nothing.
 */
class MoodleSetupCheckService
{
    /** Web-service functions the portal calls (MoodleApiClient). */
    public const REQUIRED_FUNCTIONS = [
        'core_webservice_get_site_info', 'core_user_create_users', 'core_user_update_users', 'core_user_get_users_by_field',
        'core_course_create_courses', 'core_course_get_courses', 'core_course_create_categories', 'core_course_get_categories',
        'enrol_manual_enrol_users', 'enrol_manual_unenrol_users', 'core_enrol_get_enrolled_users',
        'core_cohort_create_cohorts', 'core_cohort_add_cohort_members', 'core_cohort_delete_cohort_members',
        'gradereport_user_get_grade_items', 'mod_assign_get_assignments', 'mod_quiz_get_quizzes_by_courses',
        'auth_userkey_request_login_url',
        // Portal admins get Moodle's Manager role (2026-11-27).
        'core_role_assign_roles', 'core_role_unassign_roles',
    ];

    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly MoodleDbReader $moodleDb,
        private readonly MoodleRoleResolver $roles,
    ) {}

    /** @return array{ok: bool, account: array<string, mixed>|null, checks: list<array{key: string, label: string, status: 'OK'|'WARN'|'FAIL', detail: string, fix: string|null}>} */
    public function run(): array
    {
        $checks = [];
        $account = null;

        // 1. The web service and the account behind the token.
        try {
            $info = $this->api->getSiteInfo();
            $account = [
                'moodleUserId' => isset($info['userid']) ? (int) $info['userid'] : null,
                'username' => $info['username'] ?? null,
                'fullName' => $info['fullname'] ?? null,
                'site' => $info['sitename'] ?? null,
                'siteUrl' => $info['siteurl'] ?? null,
            ];
            $checks[] = $this->check('webservice', 'Moodle web service', 'OK', "Connected to {$account['site']} as {$account['username']} (Moodle user {$account['moodleUserId']}).");
        } catch (Throwable $e) {
            $checks[] = $this->check('webservice', 'Moodle web service', 'FAIL', 'The portal cannot call Moodle: '.$e->getMessage(), 'Check MOODLE_BASE_URL and the web-service token (LMS_API_TOKEN) in the portal settings, and that web services and the REST protocol are enabled in Moodle.');
            $info = [];
        }

        // 2. Moodle's database (read only), used for everything below.
        $db = $this->moodleDb->testConnection();
        $checks[] = $db['connected']
            ? $this->check('database', "Moodle's database", 'OK', 'Readable'.($db['moodleVersion'] ? " (Moodle {$db['moodleVersion']})" : '').'.')
            : $this->check('database', "Moodle's database", 'FAIL', 'Not readable: '.$db['error'], 'Set the MOODLE_DB_* settings so the portal can read Moodle\'s database. The checks below need it.');

        // 3. Roles, found by short name.
        $roles = $this->roles->describe();
        $fromConfig = array_keys(array_filter($roles, fn ($r) => $r['source'] === 'CONFIG'));
        $list = implode(', ', array_map(fn ($k, $r) => ($r['name'] ?? $r['shortname'])." = {$r['id']}", array_keys($roles), $roles));
        $checks[] = $fromConfig === []
            ? $this->check('roles', 'Moodle roles', 'OK', "Found in Moodle: $list.")
            : $this->check('roles', 'Moodle roles', 'WARN', 'Not found in Moodle by short name, so the configured id is used: '.implode(', ', $fromConfig).". ($list)", 'In Moodle, Site administration > Users > Permissions > Define roles: check each role\'s short name, or set MOODLE_*_ROLE_SHORTNAME in the portal settings.');

        // 4. Can the token's account enrol students and tutors?
        $userId = $account['moodleUserId'] ?? null;
        if ($userId !== null && $db['connected']) {
            $checks[] = $this->assignCheck('assign_student', 'Can enrol students', (int) $userId, $roles['student']['id'], 'Student', $account['username'] ?? "user $userId");
            $checks[] = $this->assignCheck('assign_teacher', 'Can enrol tutors', (int) $userId, $roles['editingteacher']['id'], 'Teacher', $account['username'] ?? "user $userId");
        }

        // 5. Manual enrolment, the method the portal enrols through.
        if ($db['connected']) {
            $enabled = explode(',', (string) $this->moodleDb->table('config')->where('name', 'enrol_plugins_enabled')->value('value'));
            $checks[] = in_array('manual', array_map('trim', $enabled), true)
                ? $this->check('manual_enrol', 'Manual enrolments', 'OK', 'The Manual enrolments plugin is enabled.')
                : $this->check('manual_enrol', 'Manual enrolments', 'FAIL', 'The Manual enrolments plugin is disabled, so no enrolment can be made.', 'Site administration > Plugins > Enrolments > Manage enrol plugins: enable "Manual enrolments".');
        }

        // 6. Web-service functions on the token's service.
        if ($info !== []) {
            $have = collect($info['functions'] ?? [])->pluck('name')->flip();
            $missing = array_values(array_filter(self::REQUIRED_FUNCTIONS, fn ($f) => ! $have->has($f)));
            $checks[] = $missing === []
                ? $this->check('functions', 'Web-service functions', 'OK', 'All '.count(self::REQUIRED_FUNCTIONS).' functions the portal uses are on the token\'s service.')
                : $this->check('functions', 'Web-service functions', 'FAIL', 'Missing: '.implode(', ', $missing).'.', 'Site administration > Server > Web services > External services > the portal\'s service > Functions: add the missing functions.');
        }

        // 7. Logging out of Moodle also signs out of the portal (2026-11-27).
        if ($db['connected']) {
            $logout = app(MoodleLoginPageService::class)->logoutRedirectStatus();
            $checks[] = $logout['logoutRedirectOk']
                ? $this->check('logout_redirect', 'Moodle logout signs out of the portal', 'OK', "auth_userkey's Logout redirect URL is the portal's sign-out page.")
                : $this->check('logout_redirect', 'Moodle logout signs out of the portal', 'WARN',
                    $logout['logoutRedirectUrl'] === null
                        ? "auth_userkey's Logout redirect URL is empty, so logging out of Moodle leaves people signed in to the portal."
                        : "auth_userkey's Logout redirect URL is {$logout['logoutRedirectUrl']}, not the portal's sign-out page.",
                    "Super admin: LMS sync > Moodle login page > \"Use the portal sign-out page\". Or in Moodle: Site administration > Plugins > Authentication > User key > Logout redirect URL = {$logout['recommendedLogoutRedirectUrl']}.");
        }

        // 8. Enrolments Moodle refused.
        $failed = MoodleSyncEnrollment::query()->where('sync_status', 'FAILED')->whereHas('enrollment', fn ($q) => $q->where('status', 'ENROLLED'));
        $count = (clone $failed)->count();
        $latest = $count > 0 ? (clone $failed)->orderByDesc('updated_at')->value('sync_error') : null;
        $checks[] = $count === 0
            ? $this->check('failed_enrolments', 'Failed enrolments', 'OK', 'No registered course is waiting on Moodle.')
            : $this->check('failed_enrolments', 'Failed enrolments', 'WARN', "$count registered course(s) are not on Moodle. Latest error: $latest", 'Fix the failing checks above, then press "Push All Pending" under Enrollment Sync.');

        return ['ok' => collect($checks)->every(fn ($c) => $c['status'] === 'OK'), 'account' => $account, 'checks' => $checks];
    }

    /** Site admin, or a system role that may assign $roleId and holds the capabilities enrol_manual_enrol_users needs. */
    private function assignCheck(string $key, string $label, int $userId, ?int $roleId, string $roleName, string $who): array
    {
        try {
            $admins = array_map('intval', explode(',', (string) $this->moodleDb->table('config')->where('name', 'siteadmins')->value('value')));
            if (in_array($userId, $admins, true)) {
                return $this->check($key, $label, 'OK', "$who is a site administrator, so it can assign $roleName in every course.");
            }

            $systemContextId = (int) ($this->moodleDb->table('context')->where('contextlevel', 10)->value('id') ?? 1);
            /** @var Collection<int, object> $assigned */
            $assigned = $this->moodleDb->table('role_assignments as ra')->join('role as r', 'r.id', '=', 'ra.roleid')
                ->where('ra.userid', $userId)->where('ra.contextid', $systemContextId)->get(['r.id', 'r.shortname']);
            $roleIds = $assigned->pluck('id')->map(fn ($id) => (int) $id)->all();
            $roleNames = $assigned->pluck('shortname')->implode(', ') ?: 'none';

            $mayAssign = $roleIds !== [] && $roleId !== null
                && $this->moodleDb->table('role_allow_assign')->whereIn('roleid', $roleIds)->where('allowassign', $roleId)->exists();
            $caps = $roleIds === [] ? collect() : $this->moodleDb->table('role_capabilities')->where('contextid', $systemContextId)
                ->whereIn('roleid', $roleIds)->whereIn('capability', ['moodle/role:assign', 'enrol/manual:enrol'])->get(['capability', 'permission']);
            $missingCaps = array_values(array_filter(['moodle/role:assign', 'enrol/manual:enrol'], fn ($c) => ! $caps->contains(fn ($row) => $row->capability === $c && (int) $row->permission === 1)
                || $caps->contains(fn ($row) => $row->capability === $c && (int) $row->permission === -1000)));

            if ($mayAssign && $missingCaps === []) {
                return $this->check($key, $label, 'OK', "$who's system role ($roleNames) may assign $roleName.");
            }

            $why = [];
            if ($roleIds === []) {
                $why[] = "$who has no system role";
            } else {
                if (! $mayAssign) {
                    $why[] = "its system role ($roleNames) is not allowed to assign $roleName";
                }
                if ($missingCaps !== []) {
                    $why[] = 'it lacks '.implode(' and ', $missingCaps);
                }
            }

            return $this->check($key, $label, 'FAIL', "$who cannot assign $roleName in courses: ".implode('; ', $why).". Moodle refuses with \"You don't have the permission to assign this role\".",
                "In Moodle: Site administration > Users > Permissions > Site administrators, add $who. Or Assign system roles > Manager > add $who (a Manager may assign $roleName).");
        } catch (Throwable $e) {
            return $this->check($key, $label, 'WARN', 'Could not be checked: '.$e->getMessage(), null);
        }
    }

    /** @return array{key: string, label: string, status: 'OK'|'WARN'|'FAIL', detail: string, fix: string|null} */
    private function check(string $key, string $label, string $status, string $detail, ?string $fix = null): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $status === 'OK' ? null : $fix];
    }
}
