<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates the `users` row (+ roles) for one legacy person, the same way for
 * staff, students and applicants:
 *
 * - password: the old bcrypt hash is copied as-is, so people keep their
 *   password. Nobody is forced to reset it (must_reset_password = false).
 * - username: the reg number when there is one (students sign in with it,
 *   and it is also their Moodle username), else the old username / email.
 * - email: the old email; people without one get a placeholder
 *   (config legacy_migration.placeholder_email_domain) and a warning.
 * - an email that already belongs to an account this migration did not
 *   create is an error: that record is skipped, never merged silently.
 */
class People
{
    public function __construct(private readonly RunContext $ctx, private readonly Lookups $lookups)
    {
    }

    /**
     * True (and the record skipped) when the email belongs to a staff/admin
     * account made in this portal (2026-11-13: an old applicant record of
     * someone who is now admin #7). The person is already here, so the old
     * applicant/student record is left out, not reported as an error every
     * run. Steps call this BEFORE looking up programmes or sessions, so a
     * staff member's old record with no department is not an error either.
     */
    public function leftOutAsStaff(string $legacyTable, object $row, string $entity): bool
    {
        $ctx = $this->ctx;
        $email = LegacyValues::email($row->email ?? null);
        if ($email === null || ! in_array($entity, ['applicant', 'student'], true)) {
            return false;
        }
        $taken = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->value('id');
        if ($taken === null || DB::table('legacy_id_map')->where('entity', 'user')->where('new_id', $taken)->exists()) {
            return false;
        }
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $taken)->pluck('roles.name')->map(fn ($r) => Str::lower((string) $r))->all();
        if ($roles === [] || array_intersect($roles, ['student', 'applicant']) !== []) {
            return false;
        }
        $ctx->info('EMAIL_IS_STAFF_ACCOUNT', $entity, $legacyTable, $row->id, "$email already belongs to portal account #$taken (" . implode(', ', $roles) . '). Same person, already in the portal as staff: this old record is not imported.', ['newUserId' => (int) $taken]);
        if (! $ctx->isDryRun()) {
            DB::table('legacy_migration_issues')->whereIn('code', ['EMAIL_TAKEN', 'RECORD_FAILED'])->where('legacy_table', $legacyTable)
                ->where('legacy_id', (string) $row->id)->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'resolution_note' => "Left out automatically: the email belongs to staff/admin account #$taken."]);
        }
        $ctx->skip($entity, 'The email belongs to a staff/admin account in this portal; the old record is not imported.');

        return true;
    }

    /**
     * @param  string[]  $roles  role names
     * @return int|null  new users.id, or null if the record was skipped (issue recorded)
     */
    public function createUser(string $legacyTable, object $row, array $roles, ?string $preferredUsername, string $entity): ?int
    {
        $ctx = $this->ctx;
        $email = LegacyValues::email($row->email ?? null);
        if ($email === null) {
            $slug = Str::slug($preferredUsername ?: ($row->username ?? '') ?: "$legacyTable-{$row->id}");
            $email = Str::lower(substr($slug, 0, 60) . '@' . config('legacy_migration.placeholder_email_domain'));
            $ctx->warning('PLACEHOLDER_EMAIL', $entity, $legacyTable, $row->id, "No valid email (\"" . ($row->email ?? '') . "\"); the account uses $email. Ask the person for a real email and update it.");
        }

        // Deleted on purpose by an admin (DELETE action, 2026-11-13): never
        // imported again, even though the old portal still has them.
        if (DB::table('legacy_migration_exclusions')->where('email', $email)->exists()) {
            $ctx->skip($entity, 'Deleted by an admin (DELETE action); not imported again.');

            return null;
        }

        $taken = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->value('id');
        $takenByMigration = $taken !== null
            && DB::table('legacy_id_map')->where('entity', 'user')->where('new_id', $taken)->exists();
        if ($this->leftOutAsStaff($legacyTable, $row, $entity)) {
            return null;
        }
        if ($taken !== null && ! $takenByMigration) {
            $ctx->error('EMAIL_TAKEN', $entity, $legacyTable, $row->id, "$email already belongs to account #$taken, which this migration did not create.", ['newUserId' => (int) $taken]);
            $ctx->count($entity, 'failed');

            return null;
        }
        if ($taken !== null) {
            // Same email as someone this migration already created: a second
            // legacy row for the same person (e.g. on both old tables).
            $ctx->info('LINKED_SAME_EMAIL', $entity, $legacyTable, $row->id, "Linked to account #$taken, which already has $email.", ['newUserId' => (int) $taken]);
            $this->assignRoles((int) $taken, $roles);

            return (int) $taken;
        }

        $username = $this->username($legacyTable, $row, $preferredUsername, $email, $entity);
        if ($username === null) {
            $ctx->count($entity, 'failed');

            return null;
        }

        $hash = LegacyValues::isBcrypt($row->password ?? null) ? $row->password : null;
        if ($hash === null) {
            $ctx->warning('PASSWORD_NOT_CARRIED', $entity, $legacyTable, $row->id, 'The old password could not be carried over (not bcrypt). This person must use "Forgot password" once.');
        }

        $userId = $ctx->insert('users', [
            'email' => $email,
            'username' => $username,
            'password_hash' => $hash,
            'first_name' => LegacyValues::text($row->first_name ?? null, 100),
            'middle_name' => LegacyValues::text($row->other_name ?? null, 100),
            'last_name' => LegacyValues::text($row->last_name ?? null, 100),
            'phone_number' => LegacyValues::phone($row->phone_number ?? null),
            'is_active' => true,
            'is_verified' => LegacyValues::email($row->email ?? null) !== null,
            'must_reset_password' => false,
            'imported_at' => now(),
            'imported_by' => $this->lookups->actorId() ?: null,
            'created_at' => LegacyValues::date($row->created_at ?? null) ?? now(),
            'updated_at' => now(),
        ]);
        $this->assignRoles($userId, $roles);
        $ctx->count('user', 'created');

        return $userId;
    }

    public function assignRoles(int $userId, array $roles): void
    {
        foreach ($roles as $role) {
            $roleId = $this->lookups->roleId($role);
            if ($roleId === null) {
                throw new \RuntimeException("Role `$role` does not exist.");
            }
            if ($userId > 0 && DB::table('user_roles')->where('user_id', $userId)->where('role_id', $roleId)->exists()) {
                continue;
            }
            $this->ctx->insert('user_roles', ['user_id' => $userId, 'role_id' => $roleId, 'created_at' => now()]);
        }
    }

    private function username(string $legacyTable, object $row, ?string $preferred, string $email, string $entity): ?string
    {
        if ($preferred !== null && trim($preferred) !== '') {
            $username = Str::lower(trim($preferred));
            if (strlen($username) > 100 || DB::table('users')->whereRaw('LOWER(username) = ?', [$username])->exists()) {
                $this->ctx->error('USERNAME_TAKEN', $entity, $legacyTable, $row->id, "Username \"$username\" (the reg number) is already used by another account in the new app.");

                return null;
            }

            return $username;
        }

        $base = Str::lower(trim((string) ($row->username ?? '')));
        if ($base === '' || strlen($base) > 90) {
            $base = Str::before($email, '@');
        }
        $base = substr(preg_replace('/[^a-z0-9._@-]/', '', $base) ?: 'user', 0, 90);
        $candidate = $base;
        $n = 2;
        while (DB::table('users')->whereRaw('LOWER(username) = ?', [$candidate])->exists()) {
            $candidate = $base . $n++;
        }

        return $candidate;
    }

    /** The newest application_forms row filled by an application_payments person. */
    public function form(int|string $applicationPaymentId): ?object
    {
        if (! $this->ctx->legacy->getSchemaBuilder()->hasTable('application_forms')) {
            return null;
        }

        return $this->ctx->legacy->table('application_forms')->where('user_id', $applicationPaymentId)
            ->whereNull('deleted_at')->orderByDesc('id')->first();
    }
}
