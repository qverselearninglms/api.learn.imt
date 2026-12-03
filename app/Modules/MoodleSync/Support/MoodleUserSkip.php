<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Why a Moodle user was not linked by "Pull from Moodle", and how to fix it
 * (2026-11-12, asked for by the admin: "the reasons for skipping each should
 * be stated and then the fix stated there").
 *
 * A pull only links a Moodle user to an EXISTING portal account with the
 * same email; it never creates accounts. So a skip is one of:
 *  - IN_PORTAL_NO_COURSE: no course role in Moodle, but a portal account
 *    has the same email (already imported): link it, or enrol them in a
 *    course and pull again;
 *  - NO_COURSE_YET: no role in Moodle, not in the portal yet, but in the
 *    old portal (an applicant or student there): migrate them;
 *  - NO_ROLE: no student/teacher/manager role anywhere in Moodle and not in
 *    the old portal (a guest, test or Moodle-only account);
 *  - EMAIL_DIFFERS: a portal account has the same username (reg number)
 *    but another email;
 *  - NOT_MIGRATED: the email is in the old portal but the legacy migration
 *    has not created the account yet (Students/Staff step not run live);
 *  - NO_PORTAL_ACCOUNT: nobody in the portal or the old portal has it.
 */
final class MoodleUserSkip
{
    /** @var array<string, array{email: string, name: string}> lower-cased username => portal account */
    private array $portalByUsername = [];

    /** @var array<string, true> lower-cased emails found in the old portal database */
    private array $legacyEmails = [];

    /** @var array<string, int> lower-cased email => portal account id */
    private array $portalByEmail = [];

    /** @var array<string, true> upper-cased reg numbers found in the old portal */
    private array $legacyRegs = [];

    /** @var array<int, int> portal user id => the LMS user it is linked to */
    private array $linkedTo = [];

    /** @var array<string, true> emails deleted with the DELETE action */
    private array $deleted = [];

    /** @param iterable<object> $moodleUsers rows with username and email */
    public function __construct(iterable $moodleUsers)
    {
        $usernames = [];
        $emails = [];
        foreach ($moodleUsers as $u) {
            $usernames[] = Str::lower((string) $u->username);
            $emails[] = Str::lower((string) $u->email);
        }

        foreach (array_chunk(array_values(array_unique($usernames)), 500) as $chunk) {
            foreach (User::query()->whereIn(DB::raw('LOWER(username)'), $chunk)->get(['username', 'email', 'first_name', 'last_name']) as $p) {
                $this->portalByUsername[Str::lower($p->username)] = ['email' => (string) $p->email, 'name' => trim($p->first_name.' '.$p->last_name)];
            }
        }

        foreach (array_chunk(array_values(array_unique(array_map(fn ($e) => trim($e), $emails))), 500) as $chunk) {
            foreach (User::query()->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->get(['id', 'email']) as $p) {
                $this->portalByEmail[Str::lower(trim((string) $p->email))] = (int) $p->id;
            }
        }

        foreach (array_chunk(array_values(array_unique($this->portalByEmail)), 500) as $chunk) {
            foreach (DB::table('moodle_sync_users')->whereIn('user_id', $chunk)->get(['user_id', 'moodle_user_id']) as $l) {
                $this->linkedTo[(int) $l->user_id] = (int) $l->moodle_user_id;
            }
        }

        try {
            foreach (array_chunk(array_values(array_unique($emails)), 500) as $chunk) {
                foreach (DB::table('legacy_migration_exclusions')->whereIn('email', $chunk)->pluck('email') as $e) {
                    $this->deleted[Str::lower((string) $e)] = true;
                }
            }
        } catch (Throwable) {
            // Table not migrated yet.
        }

        try {
            $legacy = DB::connection(config('legacy_migration.connection', 'legacy'));
            $schema = $legacy->getSchemaBuilder();
            foreach (['users', 'application_payments'] as $table) {
                if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'email')) {
                    continue;
                }
                foreach (array_chunk(array_values(array_unique($emails)), 500) as $chunk) {
                    foreach ($legacy->table($table)->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->pluck('email') as $e) {
                        $this->legacyEmails[Str::lower(trim((string) $e))] = true;
                    }
                }
                if ($schema->hasColumn($table, 'reg_number')) {
                    foreach (array_chunk(array_values(array_unique(array_map('strtoupper', $usernames))), 500) as $chunk) {
                        foreach ($legacy->table($table)->whereIn(DB::raw('UPPER(TRIM(reg_number))'), $chunk)->pluck('reg_number') as $r) {
                            $this->legacyRegs[Str::upper(trim((string) $r))] = true;
                        }
                    }
                }
            }
        } catch (Throwable) {
            // No legacy database configured: the NOT_MIGRATED check is skipped.
        }
    }

    /**
     * @return array{reasonCode: string, reason: string, fix: string, fixLink: ?string, fixLabel: ?string}
     */
    public function explain(object $moodleUser, ?string $moodleRole): array
    {
        $portal = $this->portalByUsername[Str::lower((string) $moodleUser->username)] ?? null;

        $email = Str::lower(trim((string) $moodleUser->email));
        $portalId = $this->portalByEmail[$email] ?? null;
        $other = $portalId !== null ? ($this->linkedTo[$portalId] ?? null) : null;
        if ($other !== null && $other !== (int) $moodleUser->id) {
            return [
                'reasonCode' => 'DUPLICATE_LMS_ACCOUNT',
                'reason' => "A second LMS account with the same email. Portal account #$portalId is already linked to LMS user #$other; this one (#{$moodleUser->id}, username {$moodleUser->username}) is a duplicate.",
                'fix' => 'Nothing is wrong with the person. DELETE removes only this duplicate LMS account (the portal account and its LMS link stay); NONE leaves it.',
                'fixLink' => null,
                'fixLabel' => null,
                'suggestedAction' => 'DELETE',
                'portalEmail' => null,
            ];
        }
        if (isset($this->deleted[$email])) {
            return [
                'reasonCode' => 'DELETED_IN_PORTAL',
                'reason' => 'Deleted from the portal with the DELETE action, but the LMS account is still there (the LMS refused or was unreachable).',
                'fix' => 'Delete it in the LMS (Site administration, Users), or upload DELETE for it again.',
                'fixLink' => null,
                'fixLabel' => null,
                'suggestedAction' => 'DELETE',
                'portalEmail' => null,
            ];
        }

        return self::describe(
            $moodleRole,
            (string) $moodleUser->email,
            $portal,
            isset($this->legacyEmails[$email]) || isset($this->legacyRegs[Str::upper(trim((string) $moodleUser->username))]),
            $this->portalByEmail[$email] ?? null,
            trim((string) $moodleUser->username),
        );
    }

    /**
     * Also the action an uploaded sheet would take for this user by default
     * (suggestedAction: VALID, LINK, CREATE_TUTOR, DELETE or NONE; see
     * MoodleUserActions) and, for LINK, the portal email to link to.
     *
     * @param  array{email: string, name: string}|null  $portalSameUsername
     * @return array{reasonCode: string, reason: string, fix: string, fixLink: ?string, fixLabel: ?string, suggestedAction: string, portalEmail: ?string}
     */
    public static function describe(?string $moodleRole, string $email, ?array $portalSameUsername, bool $inOldPortal, ?int $portalAccountId = null, ?string $username = null): array
    {
        return self::reason($moodleRole, $email, $portalSameUsername, $inOldPortal, $portalAccountId, $username) + ['portalEmail' => null];
    }

    private static function reason(?string $moodleRole, string $email, ?array $portalSameUsername, bool $inOldPortal, ?int $portalAccountId, ?string $username): array
    {
        // Already in the portal with this email (imported), just no course in
        // the LMS (2026-11-13: 16 such people were told to import again).
        if ($moodleRole === null && $portalAccountId !== null) {
            return [
                'reasonCode' => 'IN_PORTAL_NO_COURSE',
                'reason' => "Already has a portal account with this email (#$portalAccountId), so nothing needs importing. It was not linked only because they have no course in the LMS yet: the pull links people with a course role.",
                'fix' => 'If they are real: VALID (sheet or "Enrol these" here) links them to the LMS and updates their admission and student status from the old portal. DELETE removes them from the portal and the LMS. Or enrol them in a course in the LMS and pull again.',
                'fixLink' => null,
                'fixLabel' => null,
                'suggestedAction' => 'VALID',
                'portalEmail' => Str::lower(trim($email)),
            ];
        }

        // In the old portal (an applicant or student there) but no course in
        // the LMS yet: a real person, not a guest/test account (2026-11-13).
        if ($moodleRole === null && $inOldPortal) {
            return [
                'reasonCode' => 'NO_COURSE_YET',
                'reason' => 'Has an LMS account but no course yet, and is in the old portal database (an applicant or student there). The portal only links people who have a course role in the LMS.',
                'fix' => 'If they are real: VALID (sheet or "Enrol these" here) imports them from the old portal for their emails only (Students, Applicants, Payments) and links them to the LMS. DELETE removes them from the LMS and keeps them out of the portal. Tutors and admins come from the Staff step.',
                'fixLink' => '/admin/configurations/legacy-migration',
                'fixLabel' => 'Open Legacy Migration',
                'suggestedAction' => 'VALID',
            ];
        }

        if ($moodleRole === null && $username !== null && MoodleUserActions::looksLikeRegNumber($username)) {
            return [
                'reasonCode' => 'LMS_ONLY_REG_NUMBER',
                'reason' => "Only in the LMS, with no course. The username $username looks like a reg number, but no portal or old-portal record has it or the email $email.",
                'fix' => 'If they are a student: STUDENT in the sheet, with "Programme (for STUDENT)" and "Level (for STUDENT)" filled in (and the correct email in "Portal email" if the LMS one is mistyped). If not: DELETE or NONE.',
                'fixLink' => null,
                'fixLabel' => null,
                'suggestedAction' => 'STUDENT',
            ];
        }

        if ($moodleRole === null) {
            return [
                'reasonCode' => 'NO_ROLE',
                'reason' => 'Has no student, teacher or manager role in any Moodle course, so the portal does not sync this account.',
                'fix' => 'Nothing to do if this is not a portal user (a guest, a test or a site-admin account). Otherwise, in Moodle enrol them in a course with the right role, then pull again.',
                'fixLink' => null,
                'fixLabel' => null,
                'suggestedAction' => 'NONE',
            ];
        }

        if ($portalSameUsername !== null && Str::lower($portalSameUsername['email']) !== Str::lower($email)) {
            return [
                'reasonCode' => 'EMAIL_DIFFERS',
                'reason' => "A portal account with the same username ({$portalSameUsername['name']}) uses a different email: {$portalSameUsername['email']}. Accounts are matched by email.",
                'fix' => "Make the emails the same: change the email in Moodle to {$portalSameUsername['email']}, or change the portal account's email to $email. Then pull again.",
                'fixLink' => '/admin/users/summary',
                'fixLabel' => 'Open Users',
                'suggestedAction' => 'LINK',
                'portalEmail' => Str::lower($portalSameUsername['email']),
            ];
        }

        if ($inOldPortal) {
            return [
                'reasonCode' => 'NOT_MIGRATED',
                'reason' => 'This email is in the old portal database, but the legacy migration has not created the portal account yet.',
                'fix' => 'If they are real: VALID (sheet or "Enrol these" here) imports them from the old portal for their emails only (Students, Applicants, Payments) and links them to the LMS. DELETE removes them from the LMS and keeps them out of the portal. Tutors and admins come from the Staff step.',
                'fixLink' => '/admin/configurations/legacy-migration',
                'fixLabel' => 'Open Legacy Migration',
                'suggestedAction' => 'VALID',
            ];
        }

        [$fix, $link, $label] = match ($moodleRole) {
            'editingteacher' => ['Use "Create tutor accounts" here: it creates a portal tutor (tutor role and profile) with this email, linked to Moodle; they set a password with "Forgot password". If they already have a portal account, make the emails match instead.', null, null],
            'teacher' => ['Add them as a tutor in the portal with this email (Users, Tutors), or correct the email in Moodle if they already have a portal account. Then pull again.', '/admin/users/tutors', 'Open Tutors'],
            'manager' => ['Add them as staff in the portal with this email (Users, Staff), or correct the email in Moodle if they already have a portal account. Then pull again.', '/admin/users/staff', 'Open Staff'],
            default => ['If they are a real student, they need a portal student account with this email: an admitted applicant becomes a student once promoted. If they already have one, correct the email in Moodle or in the portal so both match. Then pull again.', '/admin/users/students', 'Open Students'],
        };

        return [
            'reasonCode' => 'NO_PORTAL_ACCOUNT',
            'reason' => "No portal account has the email $email, and it is not in the old portal database either.",
            'fix' => $fix,
            'fixLink' => $link,
            'fixLabel' => $label,
            'suggestedAction' => $moodleRole === 'editingteacher' ? 'CREATE_TUTOR' : 'NONE',
        ];
    }
}
