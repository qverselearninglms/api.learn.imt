<?php

namespace App\Modules\MoodleSync\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * moodle_sync_workflow.md §11-12 — thin wrapper around Moodle's REST web
 * service. Base URL / token / rest format come from config/moodle.php
 * (env-backed: MOODLE_BASE_URL / LMS_API_TOKEN), matching the
 * moodle-sync-laravel reference implementation's config pattern —
 * superseded 2026-08-21 from the original `settings` table (group
 * "moodle") approach described in the workflow doc's configuration
 * section, which is now out of date.
 */
class MoodleApiClient
{
    public function createCategories(array $categories): array
    {
        return $this->call('core_course_create_categories', ['categories' => $categories]);
    }

    /**
     * @param array<int, array{id: int, idnumber?: string, name?: string}> $categories
     * Used by MoodleSyncService::resolveCategory() to write the "unit:{id}"
     * idnumber back onto a Moodle category after manual admin resolution —
     * without this, the category would keep getting re-flagged
     * needs_mapping on every subsequent pull, since Moodle itself would
     * still show no idnumber for it.
     */
    public function updateCategories(array $categories): array
    {
        return $this->call('core_course_update_categories', ['categories' => $categories]);
    }

    /**
     * Category names come back HTML-escaped from Moodle's web service
     * ("Business &amp; Management"), but Moodle itself shows them unescaped.
     * They're decoded here, the one place categories enter the portal, so
     * every pull, reconcile and auto-map stores and compares the name as
     * Moodle displays it (found live 2026-10-09: "&amp;" in the portal).
     *
     * @param array<int, array{key: string, value: mixed}> $criteria Empty = all categories.
     */
    public function getCategories(array $criteria = []): array
    {
        return array_map(function ($category) {
            if (is_array($category) && isset($category['name']) && is_string($category['name'])) {
                $category['name'] = html_entity_decode($category['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            return $category;
        }, $this->call('core_course_get_categories', ['criteria' => $criteria]));
    }

    /**
     * Multi-Program Platform §C — same idnumber-keyed mapping pattern as
     * categories above, for Program+AcademicSession(+Level) cohorts.
     *
     * @param array<int, array{name: string, idnumber: string, description?: string, visible?: int}> $cohorts
     */
    public function createCohorts(array $cohorts): array
    {
        return $this->call('core_cohort_create_cohorts', ['cohorts' => $cohorts]);
    }

    /** @param array<int, int> $ids Empty = all cohorts. */
    public function getCohorts(array $ids = []): array
    {
        return $this->call('core_cohort_get_cohorts', ['ids' => $ids]);
    }

    /** @param array<int, array{cohorttype: array{type: string, value: mixed}, usertype: array{type: string, value: mixed}}> $members */
    public function addCohortMembers(array $members): array
    {
        return $this->call('core_cohort_add_cohort_members', ['members' => $members]);
    }

    /** @param array<int, array{cohorttype: array{type: string, value: mixed}, usertype: array{type: string, value: mixed}}> $members */
    public function deleteCohortMembers(array $members): array
    {
        return $this->call('core_cohort_delete_cohort_members', ['members' => $members]);
    }

    public function createCourses(array $courses): array
    {
        return $this->call('core_course_create_courses', ['courses' => $courses]);
    }

    public function getCourses(): array
    {
        return $this->call('core_course_get_courses', []);
    }

    /**
     * moodle_sync_workflow.md §12 — targeted single-course lookup
     * ('id'|'ids'|'shortname'|'idnumber'|'category'), instead of pulling
     * every course site-wide and filtering client-side.
     */
    public function getCoursesByField(string $field, string $value): array
    {
        return $this->call('core_course_get_courses_by_field', ['field' => $field, 'value' => $value]);
    }

    public function createUsers(array $users): array
    {
        return $this->call('core_user_create_users', ['users' => $users]);
    }

    /**
     * @param array<int, array<string, mixed>> $users each must include 'id' (the Moodle user id)
     */
    public function updateUsers(array $users): array
    {
        return $this->call('core_user_update_users', ['users' => $users]);
    }

    public function getUsers(array $criteria): array
    {
        return $this->call('core_user_get_users', ['criteria' => $criteria]);
    }

    public function getUsersByField(string $field, array $values): array
    {
        return $this->call('core_user_get_users_by_field', ['field' => $field, 'values' => $values]);
    }

    /**
     * Not called from anywhere in the normal push/pull flow — this
     * codebase never deletes a synced account automatically. Added
     * 2026-09-23 purely as a one-off manual cleanup tool for test
     * accounts created while verifying pushUser() against the real
     * Moodle instance. Not guaranteed to be enabled on the configured
     * webservice token (same caveat as unenrolUsers()).
     *
     * @param array<int, int> $userIds
     */
    public function deleteUsers(array $userIds): array
    {
        return $this->call('core_user_delete_users', ['userids' => $userIds]);
    }

    /**
     * Site-level roles (2026-11-27, MoodleSiteRoleService).
     *
     * @param  array<int, array{roleid: int, userid: int, contextid: int}>  $assignments
     */
    public function assignRoles(array $assignments): array
    {
        return $this->call('core_role_assign_roles', ['assignments' => $assignments]);
    }

    /** @param  array<int, array{roleid: int, userid: int, contextid: int}>  $unassignments */
    public function unassignRoles(array $unassignments): array
    {
        return $this->call('core_role_unassign_roles', ['unassignments' => $unassignments]);
    }

    public function enrolUsers(array $enrolments): array
    {
        return $this->call('enrol_manual_enrol_users', ['enrolments' => $enrolments]);
    }

    /**
     * @param array<int, array{userid: int, courseid: int}> $unenrolments
     * Requires enrol_manual_unenrol_users enabled on the token's external
     * service — ENROLLMENT_DRIFT.md §6 ("new — enable it on the
     * LMS_API_TOKEN service"). Not enabled by default; a call before
     * that's done in Moodle admin fails with an accessexception, which
     * bubbles up as a RuntimeException same as any other call() failure.
     */
    public function unenrolUsers(array $unenrolments): array
    {
        return $this->call('enrol_manual_unenrol_users', ['enrolments' => $unenrolments]);
    }

    /**
     * ENROLLMENT_DRIFT.md §1 — the only enrolment-read call Moodle offers,
     * and only per-course (no bulk/institution-wide listing exists), which
     * is why the drift check is per-course + a scan that loops over every
     * synced course rather than one bulk preview like Reconcile's.
     */
    public function getEnrolledUsers(int $moodleCourseId): array
    {
        return $this->call('core_enrol_get_enrolled_users', ['courseid' => $moodleCourseId]);
    }

    public function getAssignments(array $courseIds): array
    {
        return $this->call('mod_assign_get_assignments', ['courseids' => $courseIds]);
    }

    public function getQuizzesByCourses(array $courseIds): array
    {
        // Was 'course_ids' (with underscore) - Moodle's mod_quiz_external
        // declares this parameter as 'courseids', same as every other
        // mod_*_get_*_by_courses function (mod_assign_get_assignments
        // above included, already correct) - the underscore version got
        // "Invalid parameter value detected" for every course, confirmed
        // 2026-09-10.
        return $this->call('mod_quiz_get_quizzes_by_courses', ['courseids' => $courseIds]);
    }

    public function getGradeItems(int $courseId): array
    {
        return $this->call('gradereport_user_get_grade_items', ['courseid' => $courseId]);
    }

    public function getGradesTable(int $courseId, int $userId): array
    {
        return $this->call('gradereport_user_get_grades_table', ['courseid' => $courseId, 'userid' => $userId]);
    }

    /**
     * @param array<string, mixed> $params Already-shaped top-level params
     * (e.g. ['events' => ['courseids' => [...]]]) — passed straight through,
     * not re-wrapped under an extra 'options' key. Was double-wrapping this
     * until 2026-08-21: Moodle's core_calendar_get_calendar_events expects
     * 'events'/'options' as its own top-level keys, and wrapping the
     * caller's already-complete ['events' => [...]] under 'options' left no
     * top-level 'events' key at all, which Moodle rejected with
     * "Invalid parameter value detected" (invalid_parameter_exception).
     */
    public function getCalendarEvents(array $params = []): array
    {
        return $this->call('core_calendar_get_calendar_events', $params);
    }

    /**
     * Instance reset (proposal, 2026-10-05) §6.1 — site info (version,
     * enabled functions). Used both for a cheap reachability check and to
     * read which web-service functions the configured token can actually
     * call, so the reset's preview can warn about (and the job can skip)
     * any Moodle delete step the token isn't enabled for, instead of
     * failing mid-run.
     *
     * @return array{sitename?: string, siteurl?: string, functions?: list<array{name: string}>}
     */
    public function getSiteInfo(): array
    {
        return $this->call('core_webservice_get_site_info', []);
    }

    /** @param array<int, array{eventid: int, repeat: int}> $events */
    public function deleteCalendarEvents(array $events): array
    {
        return $this->call('core_calendar_delete_calendar_events', ['events' => $events]);
    }

    /** @param array<int, int> $cohortIds */
    public function deleteCohorts(array $cohortIds): array
    {
        return $this->call('core_cohort_delete_cohorts', ['cohortids' => $cohortIds]);
    }

    /** @param array<int, int> $courseIds Takes the courses' grade items, quizzes, grades and enrolments with them. */
    public function deleteCourses(array $courseIds): array
    {
        return $this->call('core_course_delete_courses', ['courseids' => $courseIds]);
    }

    /**
     * Instance reset §6.3 — checked empty (no courses, no child categories)
     * before each delete, since `recursive: 0` on some Moodle versions
     * MOVES a non-empty category's contents to its parent instead of
     * failing, which would silently reshuffle content the portal didn't
     * create. Never pass recursive: 1 — that would delete courses this
     * reset hasn't separately accounted for.
     *
     * @param array<int, array{id: int, recursive?: int}> $categories
     */
    public function deleteCategories(array $categories): array
    {
        $categories = array_map(fn (array $c) => $c + ['recursive' => 0], $categories);

        return $this->call('core_course_delete_categories', ['categories' => $categories]);
    }

    /**
     * auth_userkey_request_login_url — this Moodle instance's SSO course
     * launch (MoodleSsoService::mintLoginKey()) uses this rather than the
     * standalone /auth/userkey/generate_key.php script, so it's a real
     * webservice function, authenticated by LMS_API_TOKEN like every
     * other call here, subject to the SAME per-service enablement and
     * per-user capability (auth/userkey:generatekey) restrictions as any
     * other function - not a broader use of the token than anything else
     * in this class.
     *
     * Both a field/value pair shape and a flat idnumber-only map have been
     * tried against this instance and rejected with Moodle's generic
     * "Invalid parameter value detected" (no debuginfo returned either
     * time to narrow it down further) - this exact parameter shape is
     * still unconfirmed for this plugin version. $user is passed straight
     * through as whatever keys the caller supplies (e.g. idnumber, email)
     * so the shape can keep being adjusted here without touching
     * MoodleSsoService again.
     *
     * @param array<string, mixed> $user e.g. ['idnumber' => '5', 'email' => 'kes@example.com']
     * @return array{loginurl?: string}
     */
    /**
     * Exam clearance's Moodle exam lock (docs/two-phase-progression/README.md)
     * keeps an "Exam cleared" group per course. These four functions must be
     * added to the LMS_API_TOKEN's external service — none is in it by
     * default; a call before that fails with an accessexception, surfaced as
     * a RuntimeException like any other call() failure.
     *
     * @param array<int, array{courseid: int, name: string, description?: string, idnumber?: string}> $groups
     * @return array<int, array{id: int, courseid: int, name: string}>
     */
    public function createGroups(array $groups): array
    {
        return $this->call('core_group_create_groups', ['groups' => $groups]);
    }

    /** @return array<int, array{id: int, courseid: int, name: string}> */
    public function getCourseGroups(int $moodleCourseId): array
    {
        return $this->call('core_group_get_course_groups', ['courseid' => $moodleCourseId]);
    }

    /** @param array<int, array{groupid: int, userid: int}> $members Moodle ignores a user already in the group. */
    public function addGroupMembers(array $members): array
    {
        return $this->call('core_group_add_group_members', ['members' => $members]);
    }

    /** @param array<int, array{groupid: int, userid: int}> $members Removing a non-member is a no-op in Moodle. */
    public function deleteGroupMembers(array $members): array
    {
        return $this->call('core_group_delete_group_members', ['members' => $members]);
    }

    /** Web-service function the local_qverseexamlock Moodle plugin adds (kept in the separate moodle-plugins repository, folder qverseexamlock). */
    public const EXAM_LOCK_PLUGIN_FUNCTION = 'local_qverseexamlock_set_group_restriction';

    /** @var array<string, true>|null function names from core_webservice_get_site_info, cached for this instance (one request). */
    private ?array $siteFunctions = null;

    /**
     * Exam clearance's LMS exam activities checklist (API_CONTRACTS.md §7) —
     * a course's sections and modules. `excludecontents` drops the file
     * listings, so only module metadata comes back. Each module carries
     * `availability` (raw JSON or null) only when the token user can see
     * hidden activities / manage them in that module's context.
     *
     * @return array<int, array{id: int, name?: string, modules?: array<int, array<string, mixed>>}>
     */
    public function getCourseContents(int $courseId, bool $includeContents = false): array
    {
        return $this->call('core_course_get_contents', [
            'courseid' => $courseId,
            'options' => [['name' => 'excludecontents', 'value' => $includeContents ? '0' : '1']],
        ]);
    }

    /**
     * local_qverseexamlock_set_group_restriction — needs the plugin installed
     * on Moodle and the function added to the token's external service.
     *
     * @return array{cmid: int, restricted: bool, availability: string|null}
     */
    public function setGroupRestriction(int $cmid, int $groupId, bool $restrict): array
    {
        return $this->call(self::EXAM_LOCK_PLUGIN_FUNCTION, ['cmid' => $cmid, 'groupid' => $groupId, 'restrict' => $restrict ? 1 : 0]);
    }

    /**
     * Whether the token's external service offers $function, from
     * core_webservice_get_site_info's `functions[]` (asked once per client
     * instance). Null when the site info call itself fails, so a caller can
     * tell "not enabled" from "couldn't check".
     */
    public function hasFunction(string $function): ?bool
    {
        if ($this->siteFunctions === null) {
            try {
                $info = $this->getSiteInfo();
            } catch (RuntimeException) {
                return null;
            }
            $this->siteFunctions = [];
            foreach ($info['functions'] ?? [] as $entry) {
                if (is_array($entry) && isset($entry['name']) && is_string($entry['name'])) {
                    $this->siteFunctions[$entry['name']] = true;
                }
            }
        }

        return isset($this->siteFunctions[$function]);
    }

    /**
     * A local_qverseportal web-service function (2026-11-26, MoodleLoginPageService).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function callPlugin(string $function, array $params): array
    {
        if (! str_starts_with($function, 'local_qverseportal_')) {
            throw new RuntimeException("Not a local_qverseportal function: {$function}");
        }

        return $this->call($function, $params);
    }

    /** True only when the site info call succeeded and lists the plugin's function. */
    public function examLockPluginAvailable(): bool
    {
        return $this->hasFunction(self::EXAM_LOCK_PLUGIN_FUNCTION) === true;
    }

    public function requestLoginUrl(array $user): array
    {
        return $this->call('auth_userkey_request_login_url', ['user' => $user]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(string $function, array $params): array
    {
        $baseUrl = config('moodle.base_url');
        $token = config('moodle.api_token');

        if (empty($baseUrl) || empty($token)) {
            throw new RuntimeException('Moodle is not configured — set MOODLE_BASE_URL and LMS_API_TOKEN in .env.');
        }

        $response = Http::asForm()->post(rtrim($baseUrl, '/') . '/webservice/rest/server.php', array_merge([
            'wstoken' => $token,
            'wsfunction' => $function,
            'moodlewsrestformat' => config('moodle.rest_format', 'json'),
        ], $params));

        if ($response->failed()) {
            throw new RuntimeException("Moodle API call [{$function}] failed with HTTP {$response->status()}.");
        }

        $body = $response->json();

        if (is_array($body) && isset($body['exception'])) {
            // Moodle's own $body['message'] for an invalid_parameter_exception
            // is a fixed generic string ("Invalid parameter value detected")
            // regardless of which field/why - debuginfo is where the actual
            // reason lives (e.g. "username field can only contain lowercase
            // alphanumeric characters..."). Previously discarded entirely,
            // which is why every failed core_user_create_users call in
            // moodle_sync_users.sync_error looked identical and unactionable.
            $reason = $body['message'] ?? $body['errorcode'] ?? 'unknown error';
            if (! empty($body['debuginfo'])) {
                $reason .= ' | debuginfo: ' . $body['debuginfo'];
            }

            throw new RuntimeException("Moodle API call [{$function}] returned an error: {$reason}");
        }

        return is_array($body) ? $body : [];
    }
}
