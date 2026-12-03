<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Modules\LegacyMigration\Exceptions\LegacyMigrationException;
use App\Modules\LegacyMigration\Services\LegacyMigrationService;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies the "Action" column of an exported skipped/unmatched sheet that
 * colleagues filled in and uploaded back (2026-11-13). One row per LMS user:
 *
 *  - VALID         a real person: enrol them on the portal. Already in the
 *                  portal: link to the LMS and bring their status up to date
 *                  from the old portal. Not yet: import them from the old
 *                  portal (a migration run for these emails) and link.
 *  - DELETE        delete the portal account (login removed, email freed;
 *                  their records stay for audit, as Users > Delete does) and
 *                  the LMS account. The email is never imported again.
 *                  Admin accounts and protected LMS accounts are refused.
 *  - STUDENT       someone only in the LMS: a portal student account (and
 *                  student record) with the sheet's Programme and Level,
 *                  matric = their LMS username when it is a reg number;
 *                  "Portal email" replaces a mistyped LMS email.
 *  - CREATE_TUTOR  ("TUTOR") a portal tutor account, linked to the LMS.
 *  - LINK          link to the portal account with "Portal email".
 *  - MIGRATE       import from the old portal only (no status update).
 *  - NONE          ("IGNORE", blank) leave as is.
 *
 * Preview (apply = false) says per row what would happen and writes nothing;
 * apply does it. Rows are independent: one bad row never stops the others.
 * Anything that needs the legacy migration runs as ONE run for every row
 * that needs it, so super admin only.
 */
final class MoodleUserActions
{
    public const ACTIONS = ['VALID', 'STUDENT', 'DELETE', 'CREATE_TUTOR', 'LINK', 'MIGRATE', 'NONE'];

    private const ADMIN_ROLES = ['super_admin', 'admin'];

    /**
     * @param  list<array{moodleUserId: int, action: ?string, portalEmail?: ?string, programme?: ?string, level?: ?string}>  $rows
     * @param  Collection<int, object>  $moodleUsers  LMS `user` rows keyed by id
     * @param  Collection<int, string>  $moodleRoles  LMS role keyed by LMS user id
     * @param  list<int>  $protectedMoodleIds  never deleted (guest, site admins, sync bot)
     * @param  callable(int):?string  $deleteFromLms  deletes one LMS user, returns an error or null
     * @return array{rows: list<array>, summary: array<string, int>, migrationRun: ?array}
     */
    public static function run(array $rows, Collection $moodleUsers, Collection $moodleRoles, bool $apply, User $actor, array $protectedMoodleIds, callable $deleteFromLms): array
    {
        $out = [];
        $seen = [];
        $pending = [];    // index in $out => what the migration run does for it
        $runEmails = [];
        $refresh = [];
        $links = [];

        foreach ($rows as $row) {
            $id = (int) ($row['moodleUserId'] ?? 0);
            $action = self::normalise($row['action'] ?? null);
            $mu = $moodleUsers->get($id);
            $result = [
                'moodleUserId' => $id,
                'email' => $mu !== null ? (string) $mu->email : null,
                'name' => $mu !== null ? trim(($mu->firstname ?? '').' '.($mu->lastname ?? '')) : null,
                'action' => $action ?? Str::upper(trim((string) ($row['action'] ?? ''))),
                'status' => 'error',
                'message' => '',
            ];

            if ($mu === null) {
                $result['message'] = "No LMS user with id $id (already deleted in the LMS, or the id was changed in the sheet).";
            } elseif (isset($seen[$id])) {
                $result['message'] = 'This LMS user is listed more than once; only the first row is used.';
            } elseif ($action === null) {
                $result['message'] = 'Unknown action "'.($row['action'] ?? '').'". Use one of: '.implode(', ', self::ACTIONS).' (TUTOR and IGNORE also work).';
            } else {
                $seen[$id] = true;
                $role = $moodleRoles->get($id);
                $portalEmail = $row['portalEmail'] ?? null;
                try {
                    $plan = match ($action) {
                        'NONE' => ['skipped', 'No action.'],
                        'LINK' => self::link($mu, $role, $portalEmail, $apply),
                        'CREATE_TUTOR' => self::createTutor($mu, $role, $apply),
                        'DELETE' => self::delete($mu, $portalEmail, $apply, $actor, $protectedMoodleIds, $deleteFromLms),
                        'MIGRATE' => self::migrate($mu, $actor),
                        'VALID' => self::valid($mu, $role, $portalEmail, $apply, $actor),
                        'STUDENT' => self::student($mu, $portalEmail, $row['programme'] ?? null, $row['level'] ?? null, $apply, $actor),
                    };
                } catch (Throwable $e) {
                    report($e);
                    $plan = ['error', $e->getMessage()];
                }
                [$result['status'], $result['message']] = $plan;
                // ['ready', message, migrate?, refresh?, link?] -> part of the run
                if (($plan[2] ?? false) === true) {
                    // The old record's email when it was found by reg number
                    // (the LMS email may be mistyped).
                    $email = $plan[5] ?? Str::lower(trim((string) $mu->email));
                    $runEmails[] = $email;
                    $pending[count($out)] = true;
                    if ($plan[3] ?? false) {
                        $refresh[] = $email;
                    }
                    if ($plan[4] ?? false) {
                        $links[$email] = ['id' => (int) $mu->id, 'username' => (string) ($mu->username ?: $email), 'role' => (string) ($role ?? '')];
                    }
                }
            }
            $out[] = $result;
        }

        $run = null;
        if ($runEmails !== []) {
            $n = count(array_unique($runEmails));
            if (! $apply) {
                foreach (array_keys($pending) as $i) {
                    $out[$i]['status'] = $out[$i]['status'] === 'ready' ? 'would' : $out[$i]['status'];
                    $out[$i]['message'] .= " One migration run for the $n people who need it.";
                }
            } else {
                try {
                    $started = app(LegacyMigrationService::class)->startSelected($actor, array_values(array_unique($runEmails)), false, "LMS users sheet: $n people", $refresh, $links);
                    $run = ['id' => $started->id, 'status' => $started->status, 'error' => $started->error];
                    foreach (array_keys($pending) as $i) {
                        $out[$i]['status'] = $out[$i]['status'] === 'ready' ? 'done' : $out[$i]['status'];
                        $out[$i]['message'] .= " Migration run #{$started->id} started (follow it on the run page).";
                    }
                } catch (LegacyMigrationException $e) {
                    foreach (array_keys($pending) as $i) {
                        $out[$i]['status'] = 'error';
                        $out[$i]['message'] .= ' The migration could not start: '.$e->getMessage();
                    }
                }
            }
        }

        if ($apply) {
            foreach ($out as $r) {
                \Illuminate\Support\Facades\Log::info('LMS users sheet action', $r + ['actorId' => $actor->id]);
            }
        }

        $summary = ['total' => count($out)];
        foreach ($out as $r) {
            $summary[$r['status']] = ($summary[$r['status']] ?? 0) + 1;
        }

        return ['rows' => $out, 'summary' => $summary, 'migrationRun' => $run];
    }

    /** "create tutor", "Tutor" -> CREATE_TUTOR; blank/ignore -> NONE; "remove" -> DELETE; unknown -> null. */
    public static function normalise(?string $action): ?string
    {
        $a = Str::upper(trim((string) preg_replace('/[\s\-]+/', '_', trim((string) $action))));

        return match (true) {
            in_array($a, ['', 'NONE', 'SKIP', 'IGNORE', 'NO', 'NOTHING', 'LEAVE'], true) => 'NONE',
            in_array($a, ['VALID', 'ENROL', 'ENROLL', 'KEEP', 'APPROVE'], true) => 'VALID',
            in_array($a, ['STUDENT', 'MAKE_STUDENT', 'CREATE_STUDENT', 'MARK_AS_STUDENT'], true) => 'STUDENT',
            in_array($a, ['DELETE', 'REMOVE'], true) => 'DELETE',
            in_array($a, ['LINK', 'LINK_ACCOUNT', 'MATCH'], true) => 'LINK',
            in_array($a, ['MIGRATE', 'IMPORT', 'MIGRATION'], true) => 'MIGRATE',
            in_array($a, ['CREATE_TUTOR', 'TUTOR', 'CREATE_TUTOR_ACCOUNT', 'MAKE_TUTOR'], true) => 'CREATE_TUTOR',
            default => null,
        };
    }

    /**
     * Link a portal account to an LMS account. Also used by the migration
     * run for VALID rows once it has created the account.
     *
     * @param  string  $role  the LMS role, or '' to derive it from the portal roles
     * @return string what happened, for the run's console
     */
    public static function linkIds(int $userId, int $moodleUserId, string $username, string $role): string
    {
        $byMoodle = MoodleSyncUser::query()->where('moodle_user_id', $moodleUserId)->first();
        if ($byMoodle !== null) {
            return (int) $byMoodle->user_id === $userId ? 'already linked' : "not linked: the LMS account is already linked to portal account #{$byMoodle->user_id}";
        }
        $byUser = MoodleSyncUser::query()->where('user_id', $userId)->first();
        if ($byUser !== null) {
            return "not linked: portal account #$userId is already linked to LMS user #{$byUser->moodle_user_id}";
        }
        $user = User::query()->find($userId);
        if ($user === null) {
            return 'not linked: the portal account is gone';
        }
        $role = $role !== '' ? $role : self::roleFromPortal($user);

        DB::transaction(function () use ($user, $moodleUserId, $username, $role) {
            MoodleSyncUser::query()->create([
                'user_id' => $user->id,
                'moodle_user_id' => $moodleUserId,
                'moodle_username' => $username,
                'moodle_role' => $role,
                'sync_status' => 'SYNCED',
                'sync_direction' => 'PULL',
                'last_sync_at' => now(),
            ]);
            if ($role === 'editingteacher') {
                $t = MoodleTutors::ensure($user, $moodleUserId);
                if ($t['problem'] !== null) {
                    throw new \RuntimeException($t['problem']);
                }
            }
        });

        return "linked to portal account #$userId";
    }

    // ----------------------------------------------------------------- actions

    private static function portalUser(object $mu, ?string $portalEmail): ?User
    {
        $linked = MoodleSyncUser::query()->where('moodle_user_id', $mu->id)->value('user_id');
        if ($linked !== null && ($u = User::query()->whereNull('deleted_at')->find($linked)) !== null) {
            return $u;
        }
        $email = Str::lower(trim((string) ($portalEmail ?: $mu->email)));

        return $email === '' ? null : User::query()->whereNull('deleted_at')->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
    }

    /**
     * The LMS account the portal account is linked to, when it is ANOTHER
     * one than $mu (2026-11-13: two LMS accounts with the same email; the
     * portal account was linked to #131 and the duplicate kept showing).
     */
    private static function linkedElsewhere(?User $user, object $mu): ?int
    {
        if ($user === null) {
            return null;
        }
        $other = MoodleSyncUser::query()->where('user_id', $user->id)->value('moodle_user_id');

        return $other !== null && (int) $other !== (int) $mu->id ? (int) $other : null;
    }

    private static function duplicateMessage(User $user, int $other, object $mu): string
    {
        return 'Portal account '.self::who($user)." is already linked to LMS user #$other, which has the same email. This LMS account (#{$mu->id}, username {$mu->username}) is a duplicate: DELETE removes only this LMS account, NONE leaves it.";
    }

    private static function who(User $u): string
    {
        return '#'.$u->id.' ('.(trim($u->first_name.' '.$u->last_name) ?: $u->email).')';
    }

    /** @return array{0: string, 1: string} */
    private static function link(object $mu, ?string $moodleRole, ?string $portalEmail, bool $apply): array
    {
        $user = self::portalUser($mu, $portalEmail);
        if ($user === null) {
            return ['error', 'No portal account has the email '.($portalEmail ?: $mu->email).'. Correct "Portal email", or use VALID to import them from the old portal.'];
        }
        if (($other = self::linkedElsewhere($user, $mu)) !== null) {
            return ['skipped', self::duplicateMessage($user, $other, $mu)];
        }
        if (! $apply) {
            $existing = MoodleSyncUser::query()->where('moodle_user_id', $mu->id)->value('user_id');

            return $existing !== null && (int) $existing === $user->id
                ? ['skipped', 'Already linked to portal account '.self::who($user).'.']
                : ['would', 'Will link to portal account '.self::who($user).'.'];
        }
        $done = self::linkIds($user->id, (int) $mu->id, (string) ($mu->username ?: $mu->email), (string) ($moodleRole ?? ''));

        return [str_starts_with($done, 'not linked') ? 'error' : (str_starts_with($done, 'already') ? 'skipped' : 'done'), ucfirst($done).'.'];
    }

    /** @return array{0: string, 1: string} */
    private static function createTutor(object $mu, ?string $moodleRole, bool $apply): array
    {
        if (MoodleSyncUser::query()->where('moodle_user_id', $mu->id)->exists()) {
            $user = self::portalUser($mu, null);
            if ($user !== null && ! $user->roles()->where('name', 'tutor')->exists()) {
                if (! $apply) {
                    return ['would', 'Will give portal account '.self::who($user).' the tutor role (already linked to the LMS).'];
                }
                $t = MoodleTutors::ensure($user, (int) $mu->id);

                return $t['problem'] !== null ? ['error', $t['problem']] : ['done', 'Tutor role given to '.self::who($user).'.'];
            }

            return ['skipped', 'Already linked and already a tutor.'];
        }
        $note = $moodleRole === 'editingteacher' ? '' : ' (their LMS role is '.($moodleRole ?? 'none').', not editingteacher)';
        $existing = self::portalUser($mu, null);
        if (($other = self::linkedElsewhere($existing, $mu)) !== null) {
            return ['skipped', self::duplicateMessage($existing, $other, $mu)];
        }
        if (! $apply) {
            return ['would', ($existing !== null
                ? 'Will make portal account '.self::who($existing).' a tutor and link it'
                : "Will register {$mu->email} on the portal as a tutor; they set a password with \"Forgot password\"").$note.'.'];
        }

        $result = MoodleTutors::create($mu);
        if ($result['userId'] === null) {
            return ['error', (string) $result['problem']];
        }

        return ['done', "Tutor account #{$result['userId']} ready and linked$note."];
    }

    /**
     * @param  list<int>  $protectedMoodleIds
     * @param  callable(int):?string  $deleteFromLms
     * @return array{0: string, 1: string}
     */
    private static function delete(object $mu, ?string $portalEmail, bool $apply, User $actor, array $protectedMoodleIds, callable $deleteFromLms): array
    {
        if (in_array((int) $mu->id, $protectedMoodleIds, true)) {
            return ['error', 'Protected LMS account (guest, site administrator or the sync bot): never deleted from here.'];
        }
        $user = self::portalUser($mu, $portalEmail);
        $duplicateOf = self::linkedElsewhere($user, $mu);
        if ($duplicateOf !== null) {
            // The person is kept: only this duplicate LMS account goes.
            if (! $apply) {
                return ['would', 'Will delete only this duplicate LMS account (#'.$mu->id.'). Portal account '.self::who($user)." stays, linked to LMS user #$duplicateOf."];
            }
            MoodleSyncUser::query()->where('moodle_user_id', $mu->id)->delete();
            $lmsError = $deleteFromLms((int) $mu->id);

            return $lmsError === null
                ? ['done', "Deleted the duplicate LMS account #{$mu->id}; portal account ".self::who($user)." stays linked to LMS user #$duplicateOf."]
                : ['error', "The duplicate LMS account was NOT deleted: $lmsError"];
        }
        if ($user !== null) {
            if ($user->id === $actor->id) {
                return ['error', 'This is your own account.'];
            }
            $roles = $user->roles()->pluck('name')->map(fn ($n) => Str::lower((string) $n))->all();
            if (array_intersect($roles, self::ADMIN_ROLES) !== []) {
                return ['error', 'Portal account '.self::who($user).' is an admin account: not deleted from a sheet. Delete it in Users by hand if that is really meant.'];
            }
        }

        $portalPart = $user !== null
            ? 'portal account '.self::who($user).' ('.(implode(', ', $roles ?? []) ?: 'no roles').'; login removed, their records kept for audit)'
            : 'no portal account to delete';
        if (! $apply) {
            return ['would', "Will delete $portalPart and LMS user #{$mu->id}. The email is not imported again."];
        }

        $emails = array_filter(array_unique([Str::lower(trim((string) $mu->email)), $user !== null ? Str::lower(trim((string) $user->email)) : '']));
        if ($user !== null) {
            DB::transaction(function () use ($user, $actor, $mu) {
                MoodleSyncUser::query()->where('user_id', $user->id)->orWhere('moodle_user_id', $mu->id)->delete();
                app(UserModuleService::class)->deleteUserAccount($user, $actor, request());
            });
        } else {
            MoodleSyncUser::query()->where('moodle_user_id', $mu->id)->delete();
        }
        foreach ($emails as $email) {
            DB::table('legacy_migration_exclusions')->updateOrInsert(['email' => $email], [
                'reason' => 'DELETE action in the LMS users sheet',
                'portal_user_id' => $user?->id,
                'moodle_user_id' => (int) $mu->id,
                'excluded_by' => $actor->id,
                'created_at' => now(),
            ]);
        }

        $lmsError = $deleteFromLms((int) $mu->id);
        if ($lmsError !== null) {
            return ['error', ($user !== null ? 'Portal account deleted, but the' : 'The')." LMS account was NOT deleted: $lmsError Delete it in the LMS (Site administration, Users), or upload DELETE again."];
        }

        return ['done', ($user !== null ? 'Deleted portal account '.self::who($user).' and' : 'Deleted')." LMS user #{$mu->id}."];
    }

    /** @return array{0: string, 1: string, 2?: bool} */
    private static function migrate(object $mu, User $actor): array
    {
        [$ok, $msg] = self::legacyCheck($mu, $actor);

        return $ok ? ['ready', $msg.' Records already migrated are skipped.', true] : ['error', $msg];
    }

    /** @return array{0: string, 1: string, 2?: bool, 3?: bool, 4?: bool} */
    private static function valid(object $mu, ?string $moodleRole, ?string $portalEmail, bool $apply, User $actor): array
    {
        $email = Str::lower(trim((string) $mu->email));
        if (DB::table('legacy_migration_exclusions')->where('email', $email)->exists()) {
            return ['error', 'This email was deleted with DELETE earlier, so it is not imported again.'];
        }
        $user = self::portalUser($mu, $portalEmail) ?? self::portalUserByRegNumber($mu);
        [$inLegacy, $legacyMsg, $legacyEmail] = self::legacyCheck($mu, $actor);

        if ($user === null) {
            if (! $inLegacy) {
                return ['error', "Not in the portal and not importable: $legacyMsg Use STUDENT (with Programme and Level) for a student, TUTOR for a tutor."];
            }

            return ['ready', "Will import them from the old portal ($legacyMsg) and link them to the LMS when the run has created the account.", true, true, true, $legacyEmail];
        }
        if ($portalEmail === null && Str::lower(trim((string) $user->email)) !== Str::lower(trim((string) $mu->email))) {
            $portalEmail = (string) $user->email;   // found by reg number
        }

        // Already in the portal: link now, update the status in the run.
        [$linkStatus, $linkMsg] = self::link($mu, $moodleRole, $portalEmail, $apply);
        if ($linkStatus === 'error') {
            return [$linkStatus, $linkMsg];
        }
        if (! $inLegacy) {
            return [$linkStatus, "$linkMsg Status not updated: $legacyMsg"];
        }

        return ['ready', "$linkMsg Will update their status (admission, offer, student status and level) from the old portal ($legacyMsg).", true, true, false, $legacyEmail];
    }

    /**
     * Whether the old portal has this person, by email or by reg number (the
     * LMS username of a student), where, and the email the old record uses.
     *
     * @return array{0: bool, 1: string, 2: ?string}
     */
    private static function legacyCheck(object $mu, User $actor): array
    {
        $actor->loadMissing('roles');
        if (! $actor->hasAnyRole('super_admin')) {
            return [false, 'only a super admin can run the legacy migration.', null];
        }
        $email = Str::lower(trim((string) $mu->email));
        $reg = Str::upper(trim((string) $mu->username));
        try {
            $legacy = DB::connection(config('legacy_migration.connection', 'legacy'));
            $found = [];
            $oldEmail = null;
            foreach (['application_payments', 'users'] as $table) {
                $row = $legacy->table($table)->whereNull('deleted_at')->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first(['id', 'email']);
                $how = 'email';
                if ($row === null && self::looksLikeRegNumber($reg)) {
                    $row = $legacy->table($table)->whereNull('deleted_at')->whereRaw('UPPER(TRIM(reg_number)) = ?', [$reg])->first(['id', 'email']);
                    $how = "reg number $reg";
                }
                if ($row !== null) {
                    $found[] = "$table #{$row->id} (by $how)";
                    $oldEmail ??= Str::lower(trim((string) $row->email)) ?: null;
                }
            }
        } catch (Throwable) {
            return [false, 'the old portal database is not reachable from this server.', null];
        }

        return $found === []
            ? [false, "$email (reg number $reg) is not in the old portal database.", null]
            : [true, 'old portal: '.implode(', ', $found), $oldEmail];
    }

    public static function looksLikeRegNumber(string $username): bool
    {
        return (bool) preg_match('/^[0-9]{6,}$|^[A-Z]{2,}[\/\-]?[0-9]{2,}/i', trim($username));
    }

    private static function portalUserByRegNumber(object $mu): ?User
    {
        $reg = Str::lower(trim((string) $mu->username));
        if (! self::looksLikeRegNumber($reg)) {
            return null;
        }
        $user = User::query()->whereNull('deleted_at')->whereRaw('LOWER(username) = ?', [$reg])->first();
        if ($user !== null) {
            return $user;
        }
        $userId = DB::table('students')->whereRaw('LOWER(matric_number) = ?', [$reg])->value('user_id');

        return $userId !== null ? User::query()->whereNull('deleted_at')->find($userId) : null;
    }

    /**
     * STUDENT: a portal student for someone only in the LMS (2026-11-13:
     * Aaron Nwachukwu, LMS username = reg number, email mistyped, in neither
     * the portal nor the old portal).
     *
     * @return array{0: string, 1: string}
     */
    private static function student(object $mu, ?string $portalEmail, ?string $programme, ?string $level, bool $apply, User $actor): array
    {
        $email = Str::lower(trim((string) ($portalEmail ?: $mu->email)));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['error', "\"$email\" is not a valid email: put the right one in \"Portal email\"."];
        }
        if (DB::table('legacy_migration_exclusions')->where('email', $email)->exists()) {
            return ['error', 'This email was deleted with DELETE earlier.'];
        }
        $user = self::portalUserByRegNumber($mu) ?? User::query()->whereNull('deleted_at')->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
        if ($user !== null && DB::table('students')->where('user_id', $user->id)->exists()) {
            [$st, $msg] = self::link($mu, 'student', (string) $user->email, $apply);

            return [$st === 'error' ? 'error' : $st, 'Already a student in the portal ('.self::who($user).'). '.$msg];
        }

        [$program, $programProblem] = self::findProgramme($programme);
        if ($program === null) {
            return ['error', $programProblem];
        }
        $levelNumber = (int) preg_replace('/\D/', '', (string) $level);
        $levelId = $levelNumber > 0 ? DB::table('levels')->where('numeric_value', $levelNumber)->value('id') : null;
        if ($levelId === null) {
            return ['error', 'Fill in "Level (for STUDENT)" with a level that exists (e.g. 100, 200).'];
        }
        $reg = trim((string) $mu->username);
        $matric = self::looksLikeRegNumber($reg) ? $reg : null;
        if ($matric !== null && DB::table('students')->whereRaw('LOWER(matric_number) = ?', [Str::lower($matric)])->exists()) {
            return ['error', "Matric number $matric already belongs to another student."];
        }
        if ($user === null && User::query()->whereRaw('LOWER(username) = ?', [Str::lower($reg)])->exists()) {
            return ['error', "A portal account already uses the username $reg with another email."];
        }

        $what = ($user !== null ? 'make portal account '.self::who($user).' a student' : "register $email as a student")
            ." of {$program->code} ({$program->name}), $levelNumber level, matric ".($matric ?? '(generated)').', and link the LMS account';
        if (! $apply) {
            return ['would', 'Will '.$what.($user === null ? '; they set a password with "Forgot password".' : '.')];
        }

        $userId = DB::transaction(function () use ($user, $email, $reg, $mu, $program, $levelId, $matric) {
            if ($user === null) {
                $user = User::query()->create([
                    'email' => $email,
                    'username' => mb_substr(Str::lower($reg) ?: $email, 0, 100),
                    'password_hash' => \Illuminate\Support\Facades\Hash::make(Str::random(40)),
                    'first_name' => mb_substr((string) ($mu->firstname ?? ''), 0, 100) ?: null,
                    'last_name' => mb_substr((string) ($mu->lastname ?? ''), 0, 100) ?: null,
                    'is_active' => true,
                    'is_verified' => true,
                    'must_reset_password' => true,
                ]);
            }
            DB::table('students')->insert([
                'user_id' => $user->id,
                'matric_number' => $matric ?? app(\App\Modules\User\Services\StudentCreationService::class)->generateMatricNumber((int) $program->id),
                'program_id' => $program->id,
                'current_level_id' => $levelId,
                'entry_mode' => 'UTME',
                'mode_of_study' => 'DISTANCE',
                'admission_date' => now(),
                'status' => 'ACTIVE',
                'nationality' => 'Nigerian',
            ]);
            $studentRole = DB::table('roles')->where('name', 'student')->value('id');
            if ($studentRole !== null && ! DB::table('user_roles')->where('user_id', $user->id)->where('role_id', $studentRole)->exists()) {
                DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $studentRole, 'created_at' => now()]);
            }
            if (($applicant = DB::table('roles')->where('name', 'applicant')->value('id')) !== null) {
                DB::table('user_roles')->where('user_id', $user->id)->where('role_id', $applicant)->delete();
            }

            return (int) $user->id;
        });
        $link = self::linkIds($userId, (int) $mu->id, (string) ($mu->username ?: $email), 'student');

        return ['done', "Done: $what. LMS: $link."];
    }

    /**
     * A programme by code, by full name, or by part of the name when only one
     * matches ("economics" -> "B.Sc. Economics"); else the reason, with the
     * programmes that come close.
     *
     * @return array{0: ?object, 1: string}
     */
    public static function findProgramme(?string $text): array
    {
        $t = Str::lower(trim((string) $text));
        if ($t === '') {
            return [null, 'Fill in "Programme (for STUDENT)" with the programme code or name, and "Level (for STUDENT)" (e.g. 100).'];
        }
        $cols = ['id', 'code', 'name'];
        $exact = DB::table('programs')->whereRaw('LOWER(code) = ?', [$t])->orWhereRaw('LOWER(name) = ?', [$t])->first($cols);
        if ($exact !== null) {
            return [$exact, ''];
        }
        $like = '%'.addcslashes($t, '%_').'%';
        $close = DB::table('programs')->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like])->orderBy('name')->limit(10)->get($cols);
        if ($close->count() === 1) {
            return [$close->first(), ''];
        }

        return [null, $close->isEmpty()
            ? "No programme matches \"$text\". Use a programme code or name from Academic structure."
            : "\"$text\" matches several programmes; use one code: ".$close->map(fn ($p) => "{$p->code} ({$p->name})")->implode(', ').'.'];
    }

    /** The LMS role to record for someone with no course role yet, from their portal roles. */
    private static function roleFromPortal(User $user): string
    {
        $names = $user->roles()->pluck('name')->map(fn ($n) => Str::lower((string) $n))->all();

        return match (true) {
            in_array('tutor', $names, true) => 'editingteacher',
            in_array('student', $names, true), in_array('applicant', $names, true), $names === [] => 'student',
            default => 'manager',
        };
    }
}
