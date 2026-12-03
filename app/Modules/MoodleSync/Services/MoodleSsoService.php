<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Models\User\Student;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Multi-Structure Portal restructure, README.md §7 / api-v2.md
 * §"Course Launch (SSO)". Mints a one-time Moodle login token so a
 * student clicking a course on the portal lands inside that course in
 * Moodle, already authenticated — via the `auth_userkey` plugin's
 * auth_userkey_request_login_url webservice function (a real webservice
 * function on this Moodle instance/plugin version, called through
 * MoodleApiClient like every other sync call — not the older standalone
 * /auth/userkey/generate_key.php script pattern, which needs its own
 * separate shared secret this instance doesn't have deployed).
 */
class MoodleSsoService
{
    public function __construct(private readonly MoodleApiClient $api)
    {
    }

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 409 for each of the three documented failure cases.
     */
    public function buildCourseLaunchUrl(Student $student, int $courseOfferingId): string
    {
        $userMapping = MoodleSyncUser::query()->where('user_id', $student->user_id)->first();
        abort_if(
            $userMapping === null || $userMapping->moodle_user_id === null,
            Response::HTTP_CONFLICT,
            'Student is not yet synced to Moodle — tuition payment may not be verified, or sync failed.'
        );

        $offering = CourseOffering::query()->with('moodleSyncCourse')->findOrFail($courseOfferingId);
        $courseMapping = $offering->moodleSyncCourse;
        abort_if($courseMapping === null || $courseMapping->moodle_course_id === null, Response::HTTP_CONFLICT, 'This course has not been synced to Moodle yet.');

        $enrolled = StudentEnrollment::query()->where('student_id', $student->id)->where('offering_id', $courseOfferingId)->where('status', 'ENROLLED')->exists();
        abort_if(!$enrolled, Response::HTTP_CONFLICT, 'Student is not enrolled in this course offering.');

        $wantsUrl = '/course/view.php?id=' . $courseMapping->moodle_course_id;

        $student->loadMissing('user');

        // This Moodle instance's auth_userkey plugin has Mapping field
        // set to "ID number" (confirmed on its own settings screen), so
        // idnumber - portal User.id, set as idnumber by
        // MoodleSyncService::pushUser() - is the field that actually
        // matters here. email is sent alongside it only as a secondary
        // hint some auth_userkey_request_login_url implementations accept
        // for a fallback match; Moodle ignores fields it doesn't expect
        // rather than rejecting the whole call for extras.
        return $this->mintLoginKey((string) $student->user_id, $student->user->email, $wantsUrl);
    }

    /**
     * MISSING_BACKEND_APIS.md §2.15's POST /moodle-sync/sso/launch takes a
     * moodleCourseId directly (the frontend already has it from
     * GET /moodle-sync/courses/my's listing) rather than a portal
     * offeringId — resolves the same way, just entering from the other
     * direction, so enrollment is still verified against the matching
     * CourseOffering rather than trusting the caller's moodleCourseId
     * blindly.
     */
    public function buildCourseLaunchUrlForMoodleCourse(Student $student, int $moodleCourseId): string
    {
        // One Moodle course serves every session (2026-11-25): launch through
        // the session's offering the student is registered in, else the newest.
        $offeringIds = MoodleSyncCourse::offeringIdsFor($moodleCourseId);
        abort_if($offeringIds === [], Response::HTTP_NOT_FOUND, 'Unknown Moodle course.');
        $offeringId = \App\Models\Enrollment\StudentEnrollment::query()->where('student_id', $student->id)->whereIn('offering_id', $offeringIds)
            ->where('status', 'ENROLLED')->orderByDesc('id')->value('offering_id')
            ?? MoodleSyncCourse::currentFor($moodleCourseId)?->course_offering_id;

        return $this->buildCourseLaunchUrl($student, (int) $offeringId);
    }

    /**
     * Tutor-facing twin of buildCourseLaunchUrl(), added 2026-09-23
     * (sandbox/tutor-moodle-sync/API_CONTRACTS.md §4 — "mirrors the real,
     * live student endpoint exactly"). Same three 409-not-500 gates, in
     * the same order, just checked against CourseOfferingLecturer instead
     * of StudentEnrollment for the "actually assigned" check — all three
     * become moot in practice once pushUser()/pushLecturerAssignment()'s
     * automatic hooks (same date) have run, since a tutor reaching this
     * button would always already be synced and enrolled.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 409 for each of the three documented failure cases.
     */
    public function buildLecturerCourseLaunchUrl(Lecturer $lecturer, int $courseOfferingId): string
    {
        $userMapping = MoodleSyncUser::query()->where('user_id', $lecturer->user_id)->first();
        abort_if(
            $userMapping === null || $userMapping->moodle_user_id === null,
            Response::HTTP_CONFLICT,
            'Tutor is not yet synced to Moodle.'
        );

        $offering = CourseOffering::query()->with('moodleSyncCourse')->findOrFail($courseOfferingId);
        $courseMapping = $offering->moodleSyncCourse;
        abort_if($courseMapping === null || $courseMapping->moodle_course_id === null, Response::HTTP_CONFLICT, 'This course has not been synced to Moodle yet.');

        $assigned = CourseOfferingLecturer::query()->where('lecturer_id', $lecturer->id)->where('offering_id', $courseOfferingId)->exists();
        abort_if(!$assigned, Response::HTTP_CONFLICT, 'Tutor is not assigned to this course offering.');

        $wantsUrl = '/course/view.php?id=' . $courseMapping->moodle_course_id;

        $lecturer->loadMissing('user');

        return $this->mintLoginKey((string) $lecturer->user_id, $lecturer->user->email, $wantsUrl);
    }

    /**
     * Admin and super admin "Open LMS" button (2026-11-27): signs the
     * person in to Moodle on their own account and opens the dashboard.
     * An admin with no Moodle account yet is pushed first (matched by
     * email, else created), which also sets the id number single sign-on
     * looks for. A wrong match is fixed on LMS sync -> Moodle accounts.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 409 when the account can't be set up.
     */
    public function buildStaffLaunchUrl(User $user, array &$roleWarnings = []): string
    {
        $mapping = MoodleSyncUser::query()->where('user_id', $user->id)->first();
        if ($mapping === null || $mapping->moodle_user_id === null) {
            try {
                $mapping = app(MoodleSyncService::class)->pushUser($user->id, $user);
            } catch (Throwable $e) {
                // pushUser() records Moodle errors itself; anything that still
                // escapes (e.g. saving a first, failed mapping) is reported, not a 500.
                \Illuminate\Support\Facades\Log::warning('Admin LMS launch: account setup failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
                abort(Response::HTTP_CONFLICT, 'Your LMS account could not be set up. Link it on LMS sync, Moodle accounts, then try again.');
            }
        }
        abort_if(
            $mapping->moodle_user_id === null,
            Response::HTTP_CONFLICT,
            'Your LMS account could not be set up' . ($mapping->sync_error ? ': ' . $mapping->sync_error : '.')
        );

        // super_admin -> Moodle site administrator, admin -> Manager (2026-11-27).
        $roleWarnings = app(MoodleSiteRoleService::class)->grant($user);
        // Manager in every course, after the response (2026-11-27).
        $userId = $user->id;
        dispatch(static function () use ($userId) {
            $u = User::query()->find($userId);
            if ($u !== null) {
                app(MoodleSiteRoleService::class)->enrolInAllCourses($u);
            }
        })->afterResponse();

        return $this->mintLoginKey((string) $user->id, $user->email, '/my/');
    }

    /**
     * $idNumber is whatever value this Moodle instance's auth_userkey
     * "Mapping field" setting expects to find the user by — confirmed
     * "ID number" here, so this must be the same value set as idnumber at
     * user-creation time (MoodleSyncService::pushUser()), not a Moodle
     * user id. A different deployment with a different mapping field
     * would need a different value passed in from buildCourseLaunchUrl().
     *
     * Routed through MoodleApiClient::requestLoginUrl() (not a separate
     * raw HTTP call) so a rejection here gets the same debuginfo capture
     * as every other Moodle call in this app (MoodleApiClient::call()
     * already appends debuginfo to the exception message when Moodle
     * returns one), rather than duplicating that logic here.
     */
    protected function mintLoginKey(string $idNumber, string $email, string $wantsUrl): string
    {
        try {
            $payload = $this->api->requestLoginUrl([
                'idnumber' => $idNumber,
                'email' => $email,
            ]);
        } catch (Throwable $e) {
            // Moodle finds the person by ID number (= portal user id). A linked
            // Moodle account whose ID number is missing or old (an account
            // merged, linked by hand, made in Moodle) is corrected and the
            // key asked for again (2026-12-03).
            $why = $this->repairIdNumber($idNumber);
            if ($why === null) {
                try {
                    $payload = $this->api->requestLoginUrl(['idnumber' => $idNumber, 'email' => $email]);
                } catch (Throwable $e2) {
                    $why = $e2->getMessage();
                }
            }
            if ($why !== null) {
                $detail = $why === '' ? $e->getMessage() : $why;
                Log::warning('Moodle SSO login key refused', ['userId' => $idNumber, 'error' => $e->getMessage(), 'detail' => $detail]);
                app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
                    'lms-launch|'.$idNumber,
                    'A user could not open LMS',
                    "Portal user #{$idNumber} ({$email}) could not be signed in to LMS.\nMoodle said: ".mb_substr($e->getMessage(), 0, 300)."\nFound: ".mb_substr($detail, 0, 300),
                    ['super_admin'],
                );
                abort(Response::HTTP_BAD_GATEWAY, 'Failed to mint Moodle SSO login key: '.$e->getMessage());
            }
        }

        $loginUrl = $payload['loginurl'] ?? '';

        abort_if(
            $loginUrl === '',
            Response::HTTP_BAD_GATEWAY,
            'Moodle returned an empty login URL — check the auth_userkey plugin is enabled and the token has auth/userkey:generatekey.'
        );

        $separator = str_contains($loginUrl, '?') ? '&' : '?';

        return $loginUrl . $separator . 'wantsurl=' . urlencode($wantsUrl);
    }

    /**
     * Make the linked Moodle account carry the portal user id as its ID
     * number. Returns null when it was corrected (worth asking again), or
     * why it can't be: '' when nothing was wrong with it.
     */
    private function repairIdNumber(string $idNumber): ?string
    {
        $moodleUserId = \App\Models\MoodleSync\MoodleSyncUser::query()->where('user_id', (int) $idNumber)->value('moodle_user_id');
        if ($moodleUserId === null) {
            return 'This user has no linked LMS account.';
        }
        try {
            $mu = $this->api->getUsersByField('id', [(int) $moodleUserId])[0] ?? null;
            if ($mu === null) {
                return "The linked LMS account #{$moodleUserId} no longer exists in Moodle.";
            }
            if (! empty($mu['suspended'])) {
                return "The LMS account #{$moodleUserId} ({$mu['username']}) is suspended in Moodle.";
            }
            if ((string) ($mu['idnumber'] ?? '') === $idNumber) {
                $holders = array_filter($this->api->getUsersByField('idnumber', [$idNumber]), fn ($u) => (int) $u['id'] !== (int) $moodleUserId);

                return $holders !== []
                    ? 'Another LMS account ('.implode(', ', array_map(fn ($u) => "#{$u['id']} {$u['username']}", $holders)).") also has ID number {$idNumber}."
                    : '';
            }
            foreach ($this->api->getUsersByField('idnumber', [$idNumber]) as $other) {
                if ((int) $other['id'] !== (int) $moodleUserId) {
                    return "LMS account #{$other['id']} ({$other['username']}) holds ID number {$idNumber}; the linked account is #{$moodleUserId}.";
                }
            }
            $this->api->updateUsers([['id' => (int) $moodleUserId, 'idnumber' => $idNumber]]);
            Log::info('Moodle ID number corrected for SSO', ['userId' => $idNumber, 'moodleUserId' => $moodleUserId, 'was' => $mu['idnumber'] ?? null]);

            return null;
        } catch (Throwable $e) {
            return 'Checking the LMS account failed: '.$e->getMessage();
        }
    }
}
