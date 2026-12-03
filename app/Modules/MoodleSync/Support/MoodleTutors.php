<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A Moodle "editingteacher" is a tutor in the portal (2026-11-12): the
 * `tutor` role plus a lecturers row, which is what the Tutors page lists.
 *
 * - ensure(): for a portal account the pull linked by email.
 * - create(): for an editingteacher with no portal account, on an admin's
 *   explicit request (POST /moodle-sync/users/create-tutors). The account
 *   gets a random password and must set its own: no email is sent, the tutor
 *   uses "Forgot password" with the Moodle email.
 */
final class MoodleTutors
{
    /** @return array{roleAdded: bool, profileCreated: bool, problem: ?string} */
    public static function ensure(User $user, int $moodleUserId): array
    {
        $roleId = Role::query()->firstOrCreate(['name' => 'tutor'], ['description' => 'Tutor'])->id;
        $roleAdded = false;
        if (! UserRole::query()->where('user_id', $user->id)->where('role_id', $roleId)->exists()) {
            UserRole::query()->create(['user_id' => $user->id, 'role_id' => $roleId, 'major_program_id' => null]);
            $roleAdded = true;
        }

        if (DB::table('lecturers')->where('user_id', $user->id)->exists()) {
            return ['roleAdded' => $roleAdded, 'profileCreated' => false, 'problem' => null];
        }
        $departmentId = DB::table('staff')->where('user_id', $user->id)->value('department_id') ?? self::defaultDepartmentId();
        if ($departmentId === null) {
            return ['roleAdded' => $roleAdded, 'profileCreated' => false, 'problem' => 'No department exists yet, so no tutor profile was created (it needs one). Create the academic structure, then pull again.'];
        }

        $staffNumber = 'MDL-TUT-'.$moodleUserId;
        for ($i = 2; DB::table('lecturers')->where('staff_number', $staffNumber)->exists(); $i++) {
            $staffNumber = 'MDL-TUT-'.$moodleUserId.'-'.$i;
        }
        DB::table('lecturers')->insert([
            'user_id' => $user->id,
            'staff_number' => $staffNumber,
            'department_id' => (int) $departmentId,
            'designation' => (string) config('legacy_migration.defaults.designation', 'Tutor'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['roleAdded' => $roleAdded, 'profileCreated' => true, 'problem' => null];
    }

    /**
     * @return array{userId: ?int, problem: ?string}
     */
    public static function create(object $moodleUser): array
    {
        $email = Str::lower(trim((string) $moodleUser->email));
        $username = trim((string) $moodleUser->username) ?: $email;
        // Already in the portal with this email (any letter case): link it and
        // make it a tutor instead of creating a second account.
        $existing = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
        if ($existing !== null) {
            // Already linked to ANOTHER LMS account with this email: this one
            // is a duplicate; never move the link (2026-11-13).
            $other = MoodleSyncUser::query()->where('user_id', $existing->id)->value('moodle_user_id');
            if ($other !== null && (int) $other !== (int) $moodleUser->id) {
                return ['userId' => null, 'problem' => "Portal account #{$existing->id} is already linked to LMS user #$other (same email); LMS user #{$moodleUser->id} is a duplicate. Delete the duplicate in the LMS."];
            }

            return DB::transaction(function () use ($existing, $moodleUser, $email) {
                $result = self::ensure($existing, (int) $moodleUser->id);
                if ($result['problem'] !== null) {
                    return ['userId' => null, 'problem' => $result['problem']];
                }
                self::link($existing, $moodleUser, $email);

                return ['userId' => (int) $existing->id, 'problem' => null];
            });
        }
        if (User::query()->whereRaw('LOWER(username) = ?', [Str::lower($username)])->exists()) {
            return ['userId' => null, 'problem' => "A portal account already uses the username $username with another email. Make the emails the same instead."];
        }

        return DB::transaction(function () use ($moodleUser, $email, $username) {
            $user = User::query()->create([
                'email' => $email,
                'username' => mb_substr($username, 0, 100),
                'password_hash' => Hash::make(Str::random(40)),
                'first_name' => mb_substr((string) ($moodleUser->firstname ?? ''), 0, 100) ?: null,
                'last_name' => mb_substr((string) ($moodleUser->lastname ?? ''), 0, 100) ?: null,
                'is_active' => true,
                'is_verified' => true,
                'must_reset_password' => true,
            ]);
            $result = self::ensure($user, (int) $moodleUser->id);
            if ($result['problem'] !== null) {
                throw new \RuntimeException($result['problem']);
            }
            self::link($user, $moodleUser, $email);

            return ['userId' => (int) $user->id, 'problem' => null];
        });
    }

    private static function link(User $user, object $moodleUser, string $email): void
    {
        MoodleSyncUser::query()->updateOrCreate(['user_id' => $user->id], [
            'moodle_user_id' => $moodleUser->id,
            'moodle_username' => $moodleUser->username ?: $email,
            'moodle_role' => 'editingteacher',
            'sync_status' => 'SYNCED',
            'sync_direction' => 'PULL',
            'last_sync_at' => now(),
        ]);
    }

    /** The import's default department ("ODL General Studies"), else the first one. */
    private static function defaultDepartmentId(): ?int
    {
        $mapped = DB::table('legacy_id_map')->where('legacy_table', 'default')->where('legacy_id', 'department')->where('entity', 'department')->value('new_id');
        $id = $mapped !== null && DB::table('departments')->where('id', $mapped)->exists()
            ? $mapped
            : DB::table('departments')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }
}
