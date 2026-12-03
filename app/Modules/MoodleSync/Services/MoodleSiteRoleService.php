<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moodle site roles for portal admins (2026-11-27):
 *
 *   portal super_admin -> Moodle site administrator (the local_qverseportal
 *                         plugin's set_site_admin; standard web services
 *                         can't change site administrators)
 *   portal admin       -> Moodle Manager role at site level (core_role_assign_roles)
 *   both               -> enrolled as Manager in every Moodle course
 *
 * grant() runs on every "Open LMS" click and after roles are given.
 * revoke() runs only when that portal role is taken away, so a Moodle
 * manager or administrator made by hand in Moodle is never touched.
 * Never throws: problems come back as warnings.
 */
class MoodleSiteRoleService
{
    public const SITE_ADMIN_FUNCTION = 'local_qverseportal_set_site_admin';

    private const SYSTEM_CONTEXT_LEVEL = 10;

    private const COURSE_CONTEXT_LEVEL = 50;

    /** Portal roles enrolled as Manager in every Moodle course. */
    public const PORTAL_ADMIN_ROLES = ['admin', 'super_admin'];

    public function __construct(
        private readonly MoodleApiClient $api,
        private readonly MoodleDbReader $moodleDb,
        private readonly MoodleRoleResolver $roles,
    ) {}

    /**
     * Gives the Moodle roles the person's portal roles call for.
     *
     * @return list<string> warnings
     */
    public function grant(User $user): array
    {
        $moodleUserId = $this->moodleUserId($user);
        if ($moodleUserId === null) {
            return [];
        }
        $names = $this->roleNames($user);
        $warnings = [];
        if (in_array('admin', $names, true)) {
            $warnings = array_merge($warnings, $this->setManager($moodleUserId, true));
        }
        if (in_array('super_admin', $names, true)) {
            $warnings = array_merge($warnings, $this->setSiteAdmin($moodleUserId, true));
        }

        return $warnings;
    }

    /**
     * After a portal role was taken away: takes away the Moodle role it gave,
     * unless the person still holds that portal role (e.g. another grant).
     *
     * @return list<string> warnings
     */
    public function revoke(User $user, string $removedRole): array
    {
        $moodleUserId = $this->moodleUserId($user);
        $removedRole = strtolower($removedRole);
        if ($moodleUserId === null || in_array($removedRole, $this->roleNames($user), true)) {
            return [];
        }

        $warnings = match ($removedRole) {
            'admin' => $this->setManager($moodleUserId, false),
            'super_admin' => $this->setSiteAdmin($moodleUserId, false),
            default => [],
        };
        if (in_array($removedRole, self::PORTAL_ADMIN_ROLES, true) && ! $this->isPortalAdmin($user)) {
            $warnings = array_merge($warnings, $this->leaveAllCourses($moodleUserId));
        }

        return $warnings;
    }

    /**
     * Admins and super admins are enrolled as Manager in every Moodle course
     * (2026-11-27), so the courses are on their Moodle dashboard and they
     * appear in each course. Only courses they aren't Manager in yet are
     * sent; courses without manual enrolment are skipped. Runs after "Open
     * LMS", after the role is given, and daily (moodle:sync-admin-access),
     * which picks up new courses.
     *
     * @return array{enrolled: int, failed: int, warnings: list<string>}
     */
    public function enrolInAllCourses(User $user): array
    {
        $moodleUserId = $this->moodleUserId($user);
        if ($moodleUserId === null || ! $this->isPortalAdmin($user)) {
            return ['enrolled' => 0, 'failed' => 0, 'warnings' => []];
        }

        try {
            $managerId = $this->roles->id('manager');
            $courseIds = $this->moodleDb->table('course')->where('id', '!=', 1)->pluck('id')->map(fn ($id) => (int) $id);
            $manual = $this->moodleDb->table('enrol')->where('enrol', 'manual')->pluck('courseid')->map(fn ($id) => (int) $id)->unique();
            $already = $this->managerCourseIds($moodleUserId, $managerId);
            $todo = $courseIds->intersect($manual)->diff($already)->values();
        } catch (Throwable $e) {
            Log::warning('Moodle course list for admin enrolment failed', ['moodleUserId' => $moodleUserId, 'error' => $e->getMessage()]);

            return ['enrolled' => 0, 'failed' => 0, 'warnings' => ['Moodle courses could not be read: '.$e->getMessage()]];
        }

        $enrolled = $failed = 0;
        $errors = [];
        $row = fn (int $courseId) => ['roleid' => $managerId, 'userid' => $moodleUserId, 'courseid' => $courseId];
        foreach ($todo->chunk(100) as $chunk) {
            try {
                $this->api->enrolUsers($chunk->map($row)->values()->all());
                $enrolled += $chunk->count();
            } catch (Throwable) {
                // One bad course fails the batch: send them one by one.
                foreach ($chunk as $courseId) {
                    try {
                        $this->api->enrolUsers([$row($courseId)]);
                        $enrolled++;
                    } catch (Throwable $e) {
                        $failed++;
                        $errors[$e->getMessage()] = true;
                    }
                }
            }
        }
        if ($failed > 0) {
            Log::warning('Admin Manager enrolment failed in some Moodle courses', ['moodleUserId' => $moodleUserId, 'failed' => $failed, 'errors' => array_keys($errors)]);
        }

        return ['enrolled' => $enrolled, 'failed' => $failed,
            'warnings' => $failed > 0 ? ["Not enrolled as Manager in $failed Moodle course(s): ".implode('; ', array_slice(array_keys($errors), 0, 3))] : []];
    }

    /**
     * No longer an admin or super admin: out of the courses where they are
     * Manager. Where they have another role too (e.g. they teach it), only
     * the Manager role goes and they stay enrolled.
     *
     * @return list<string>
     */
    private function leaveAllCourses(int $moodleUserId): array
    {
        try {
            $managerId = $this->roles->id('manager');
            $rows = $this->moodleDb->table('role_assignments as ra')->join('context as c', 'c.id', '=', 'ra.contextid')
                ->where('c.contextlevel', self::COURSE_CONTEXT_LEVEL)->where('ra.userid', $moodleUserId)
                ->get(['c.id as contextid', 'c.instanceid as courseid', 'ra.roleid']);
            $failed = 0;
            foreach ($rows->groupBy('courseid') as $courseId => $assignments) {
                $manager = $assignments->firstWhere('roleid', $managerId);
                if ($manager === null) {
                    continue;
                }
                try {
                    $assignments->count() > 1
                        ? $this->api->unassignRoles([['roleid' => $managerId, 'userid' => $moodleUserId, 'contextid' => (int) $manager->contextid]])
                        : $this->api->unenrolUsers([['userid' => $moodleUserId, 'courseid' => (int) $courseId]]);
                } catch (Throwable) {
                    $failed++;
                }
            }

            return $failed > 0 ? ["Still Manager in $failed Moodle course(s); remove them in Moodle."] : [];
        } catch (Throwable $e) {
            Log::warning('Removing admin Manager enrolments failed', ['moodleUserId' => $moodleUserId, 'error' => $e->getMessage()]);

            return ['Manager enrolments could not be removed: '.$e->getMessage()];
        }
    }

    /** @return \Illuminate\Support\Collection<int, int> courses where the user holds Manager */
    private function managerCourseIds(int $moodleUserId, int $managerId)
    {
        return $this->moodleDb->table('role_assignments as ra')->join('context as c', 'c.id', '=', 'ra.contextid')
            ->where('c.contextlevel', self::COURSE_CONTEXT_LEVEL)->where('ra.userid', $moodleUserId)->where('ra.roleid', $managerId)
            ->pluck('c.instanceid')->map(fn ($id) => (int) $id);
    }

    private function isPortalAdmin(User $user): bool
    {
        return array_intersect(self::PORTAL_ADMIN_ROLES, $this->roleNames($user)) !== [];
    }

    /** @return list<string> */
    private function setManager(int $moodleUserId, bool $on): array
    {
        try {
            $contextId = (int) $this->moodleDb->table('context')->where('contextlevel', self::SYSTEM_CONTEXT_LEVEL)->value('id');
            $roleId = $this->roles->id('manager');
            $has = $this->moodleDb->table('role_assignments')
                ->where('contextid', $contextId)->where('roleid', $roleId)->where('userid', $moodleUserId)->exists();
            if ($has === $on) {
                return [];
            }
            $row = [['roleid' => $roleId, 'userid' => $moodleUserId, 'contextid' => $contextId]];
            $on ? $this->api->assignRoles($row) : $this->api->unassignRoles($row);

            return [];
        } catch (Throwable $e) {
            Log::warning('Moodle manager role change failed', ['moodleUserId' => $moodleUserId, 'on' => $on, 'error' => $e->getMessage()]);

            return ['The Moodle Manager role could not be '.($on ? 'given' : 'removed').': '.$e->getMessage()
                .' Enable core_role_assign_roles and core_role_unassign_roles on the portal\'s Moodle web service.'];
        }
    }

    /** @return list<string> */
    private function setSiteAdmin(int $moodleUserId, bool $on): array
    {
        try {
            $admins = array_map('intval', array_filter(explode(',', (string) $this->moodleDb->table('config')->where('name', 'siteadmins')->value('value'))));
            if (in_array($moodleUserId, $admins, true) === $on) {
                return [];
            }
            $this->api->callPlugin(self::SITE_ADMIN_FUNCTION, ['userid' => $moodleUserId, 'siteadmin' => $on ? 1 : 0]);

            return [];
        } catch (Throwable $e) {
            Log::warning('Moodle site administrator change failed', ['moodleUserId' => $moodleUserId, 'on' => $on, 'error' => $e->getMessage()]);

            return ['Moodle site administrator could not be '.($on ? 'given' : 'removed').': '.$e->getMessage()
                .' Install the updated local_qverseportal plugin and add '.self::SITE_ADMIN_FUNCTION.' to the portal\'s Moodle web service.'];
        }
    }

    private function moodleUserId(User $user): ?int
    {
        $id = MoodleSyncUser::query()->where('user_id', $user->id)->value('moodle_user_id');

        return $id !== null ? (int) $id : null;
    }

    /** @return list<string> */
    private function roleNames(User $user): array
    {
        return $user->roles()->pluck('name')->map(fn ($n) => strtolower((string) $n))->unique()->values()->all();
    }
}
