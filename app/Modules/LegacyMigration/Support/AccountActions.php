<?php

namespace App\Modules\LegacyMigration\Support;

use App\Models\LegacyMigration\LegacyMigrationIssue;
use App\Models\User;
use App\Modules\LegacyMigration\Exceptions\LegacyMigrationException;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One-click account fixes offered on Link LMS accounts issues (2026-11-17):
 *
 *  - GIVE_LMS_ACCOUNT (MOODLE_ACCOUNT_SHARED): the LMS account is held by a
 *    second portal account for the same person (made when users were pulled
 *    from the LMS before the migration, e.g. gift.ejulefu92@ for Chinyere).
 *    The holder's student records move to the migrated person, the LMS link
 *    moves with them, and the holder is deleted.
 *  - DELETE_ACCOUNT (NO_MOODLE_ACCOUNT on a student): an unwanted account
 *    such as a test login. Deleted the app's usual way: login removed,
 *    records kept.
 *
 * Staff accounts are never touched, and a holder the migration itself made
 * (a real old person) or one with completed payments is refused: those need
 * a person to look at them.
 */
final class AccountActions
{
    private const STAFF_ROLES = ['admin', 'super_admin', 'superadmin', 'tutor', 'hod', 'dean', 'bursar', 'registrar', 'manager'];

    public function __construct(private readonly UserModuleService $users)
    {
    }

    /**
     * Buttons for an issue.
     *
     * @return list<array{key: string, label: string, confirm: string}>
     */
    public function for(LegacyMigrationIssue $issue): array
    {
        if ($issue->resolved_at !== null) {
            return [];
        }
        if ($issue->step === 'verify') {
            return $this->forCheck($issue);
        }
        if ($issue->step !== 'moodle_links') {
            return [];
        }
        $ctx = (array) ($issue->context ?? []);
        $target = (int) ($ctx['newUserId'] ?? 0);
        if ($target === 0) {
            return [];
        }

        if ($issue->code === 'MOODLE_ACCOUNT_SHARED' && ! empty($ctx['linkedUserId'])) {
            $holder = DB::table('users')->where('id', (int) $ctx['linkedUserId'])->whereNull('deleted_at')->first(['id', 'email', 'username']);
            if ($holder === null) {
                return [];
            }

            return [[
                'key' => 'GIVE_LMS_ACCOUNT',
                'label' => "Merge portal account #{$holder->id} ({$holder->email}) into this person and delete it",
                'confirm' => "Portal account #{$holder->id} ({$holder->email}, {$holder->username}) is deleted. Its student records (course registrations, results, LMS enrolments and grades) move to portal user #$target ({$ctx['email']}), and so does LMS account #{$ctx['moodleUserId']}. Only do this if both are the same person.",
            ]];
        }

        if ($issue->code === 'NO_MOODLE_ACCOUNT' && $issue->severity === 'warning') {
            return [[
                'key' => 'DELETE_ACCOUNT',
                'label' => "Delete portal account #$target ({$ctx['email']})",
                'confirm' => "Portal account #$target ({$ctx['email']}) is deleted: it can no longer log in and is not sent to the LMS. Its records (payments, registrations) are kept for the books.",
            ]];
        }

        return [];
    }

    /**
     * Check results (verify step) buttons (2026-11-17).
     *
     * @return list<array{key: string, label: string, confirm: string}>
     */
    private function forCheck(LegacyMigrationIssue $issue): array
    {
        $ctx = (array) ($issue->context ?? []);
        $table = $issue->legacy_table;
        $id = $issue->legacy_id;
        if ($table === null || $id === null) {
            return [];
        }
        $userId = $this->mappedUser($table, $id);
        $email = LegacyValues::email(isset($ctx['email']) ? (string) $ctx['email'] : null)
            ?? ($userId !== null ? LegacyValues::email((string) DB::table('users')->where('id', $userId)->value('email')) : null);

        if ($issue->code === 'NOT_MIGRATED') {
            $out = [];
            if ($email !== null && empty($ctx['staff'])) {
                $out[] = ['key' => 'IMPORT_PERSON', 'label' => 'Import this person now',
                    'confirm' => "Runs the Students, Applicants and Payments steps for real, for $email only. If the reason in the message is not fixed yet, the run reports it again."];
            }
            if ($email !== null) {
                $out[] = ['key' => 'LEAVE_OUT', 'label' => 'Leave out (test or unwanted account)',
                    'confirm' => "$email is never imported, and Check results stops reporting it. Their old record stays in the archive. Undo by deleting the row from legacy_migration_exclusions."];
            }

            return $out;
        }
        if ($issue->code === 'PAID_FEE_NOT_CREDITED' && $email !== null && $userId !== null) {
            return [['key' => 'IMPORT_PERSON', 'label' => 'Credit as paid (re-run payments for this person)',
                'confirm' => "Runs the Payments step for real for $email only. Fees the old portal marks as paid are recorded as PAID invoices, so they are not charged again. The Bursary can see these in the person's invoices."]];
        }
        if ($issue->code === 'PASSWORD_DIFFERS' && $issue->severity === 'error' && $userId !== null) {
            $u = DB::table('users')->where('id', $userId)->first(['email', 'last_login_at']);

            return [['key' => 'RESTORE_PASSWORD', 'label' => 'Restore old password',
                'confirm' => "Portal account #$userId ({$u?->email}) gets back the password it had on the old portal. Any password set in the new app stops working"
                    .($u?->last_login_at ? " (they last signed in here on {$u->last_login_at}, so they may have changed it on purpose)" : '').'.']];
        }

        return [];
    }

    private function mappedUser(string $table, string $id): ?int
    {
        $v = DB::table('legacy_id_map')->where('legacy_table', $table)->where('legacy_id', $id)->where('entity', 'user')->value('new_id');

        return $v === null ? null : (int) $v;
    }

    /** Runs an action; returns what was done, in words. */
    public function run(LegacyMigrationIssue $issue, string $key, User $actor, Request $request): string
    {
        $offered = collect($this->for($issue))->firstWhere('key', $key);
        if ($offered === null) {
            throw new LegacyMigrationException('VALIDATION', 'That action is not available for this issue (already done, or the issue changed). Refresh the list.');
        }
        $ctx = (array) $issue->context;

        $done = match ($key) {
            'GIVE_LMS_ACCOUNT' => $this->giveLmsAccount((int) $ctx['linkedUserId'], (int) $ctx['newUserId'], (int) $ctx['moodleUserId'], $actor, $request),
            'DELETE_ACCOUNT' => $this->deleteAccount((int) $ctx['newUserId'], $actor, $request),
            'IMPORT_PERSON' => $this->importPerson($issue, $actor),
            'LEAVE_OUT' => $this->leaveOut($issue, $actor),
            'RESTORE_PASSWORD' => $this->restorePassword($issue, $actor),
        };

        $issue->forceFill(['resolved_at' => now(), 'resolved_by' => $actor->id, 'resolution_note' => mb_substr($done, 0, 1000)])->save();

        return $done;
    }

    private function giveLmsAccount(int $holderId, int $targetId, int $moodleUserId, User $actor, Request $request): string
    {
        $holder = User::query()->whereNull('deleted_at')->find($holderId);
        $target = User::query()->whereNull('deleted_at')->find($targetId);
        if ($holder === null || $target === null || $holderId === $targetId) {
            throw new LegacyMigrationException('VALIDATION', 'One of the two accounts no longer exists.');
        }
        $this->refuseStaff($holder);
        if (DB::table('legacy_id_map')->where('new_table', 'users')->where('new_id', $holderId)->exists()) {
            throw new LegacyMigrationException('VALIDATION', "Portal account #$holderId was migrated from the old portal too, so it is a real old record, not an LMS copy. Check both people by hand.");
        }
        $link = DB::table('moodle_sync_users')->where('moodle_user_id', $moodleUserId)->first(['id', 'user_id']);
        if ($link === null || (int) $link->user_id !== $holderId) {
            throw new LegacyMigrationException('VALIDATION', "LMS account #$moodleUserId is no longer linked to portal account #$holderId. Re-run the Link LMS accounts step.");
        }
        if (DB::table('moodle_sync_users')->where('user_id', $targetId)->exists()) {
            throw new LegacyMigrationException('VALIDATION', "Portal user #$targetId already has an LMS account of their own.");
        }

        $fromStudent = DB::table('students')->where('user_id', $holderId)->value('id');
        $toStudent = DB::table('students')->where('user_id', $targetId)->value('id');
        if ($fromStudent !== null && $toStudent === null) {
            throw new LegacyMigrationException('VALIDATION', "Portal user #$targetId has no student record to receive #$holderId's records.");
        }
        $refs = self::referencingColumns('students');
        if ($fromStudent !== null && ($paid = DB::table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('invoices.student_id', $fromStudent)->where('payments.status', 'COMPLETED')->count()) > 0) {
            throw new LegacyMigrationException('VALIDATION', "Portal account #$holderId has $paid completed payment(s). Have the Bursary check them before merging.");
        }

        $moved = [];
        DB::transaction(function () use ($fromStudent, $toStudent, $refs, $link, $targetId, &$moved) {
            if ($fromStudent !== null) {
                foreach ($refs as [$t, $c]) {
                    // IGNORE: a row the person already has (same course
                    // registration, same result) stays on the old record.
                    $n = DB::update("UPDATE IGNORE `$t` SET `$c` = ? WHERE `$c` = ?", [$toStudent, $fromStudent]);
                    if ($n > 0) {
                        $moved["$t.$c"] = $n;
                    }
                }
            }
            // The link row itself moves, so its enrolment and grade rows stay attached.
            DB::table('moodle_sync_users')->where('id', $link->id)->update(['user_id' => $targetId, 'updated_at' => now()]);
        });

        if ($fromStudent !== null) {
            DB::table('students')->where('id', $fromStudent)->update(['status' => 'WITHDRAWN']);
        }
        $this->users->deleteUserAccount($holder, $actor, $request);

        return "Portal account #$holderId ({$holder->email}) merged into #$targetId and deleted; LMS account #$moodleUserId now belongs to #$targetId. Moved: "
            .($moved === [] ? 'nothing else' : collect($moved)->map(fn ($n, $k) => "$k $n")->implode(', ')).'.';
    }

    private function emailFor(LegacyMigrationIssue $issue): string
    {
        $ctx = (array) ($issue->context ?? []);
        $userId = $this->mappedUser((string) $issue->legacy_table, (string) $issue->legacy_id);
        $email = LegacyValues::email(isset($ctx['email']) ? (string) $ctx['email'] : null)
            ?? ($userId !== null ? LegacyValues::email((string) DB::table('users')->where('id', $userId)->value('email')) : null);
        if ($email === null) {
            throw new LegacyMigrationException('VALIDATION', 'This record has no usable email.');
        }

        return $email;
    }

    private function importPerson(LegacyMigrationIssue $issue, User $actor): string
    {
        $email = $this->emailFor($issue);
        $run = app(\App\Modules\LegacyMigration\Services\LegacyMigrationService::class)
            ->startSelected($actor, [$email], false, "Check results issue #{$issue->id}: $email");

        return "Started run #{$run->id} for $email. Open Runs to watch it, then run Check results again.";
    }

    private function leaveOut(LegacyMigrationIssue $issue, User $actor): string
    {
        $email = $this->emailFor($issue);
        DB::table('legacy_migration_exclusions')->updateOrInsert(['email' => $email], [
            'reason' => mb_substr("Left out from Check results (issue #{$issue->id}, {$issue->legacy_table} #{$issue->legacy_id})", 0, 255),
            'portal_user_id' => null,
            'moodle_user_id' => null,
            'excluded_by' => $actor->id,
            'created_at' => now(),
        ]);

        return "$email is left out: never imported, and not reported again.";
    }

    private function restorePassword(LegacyMigrationIssue $issue, User $actor): string
    {
        $userId = $this->mappedUser((string) $issue->legacy_table, (string) $issue->legacy_id);
        $user = $userId !== null ? User::query()->whereNull('deleted_at')->find($userId) : null;
        if ($user === null) {
            throw new LegacyMigrationException('VALIDATION', 'The new account for this record no longer exists.');
        }
        $old = DB::connection(config('legacy_migration.connection', 'legacy'))->table((string) $issue->legacy_table)
            ->where('id', (int) $issue->legacy_id)->value('password');
        if (! is_string($old) || ! LegacyValues::isBcrypt($old)) {
            throw new LegacyMigrationException('VALIDATION', 'The old record has no usable password to restore.');
        }
        $user->forceFill(['password_hash' => $old])->save();
        app(\App\Modules\Audit\Services\AuditService::class)->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'User', 'entityId' => $user->id,
            'oldValues' => ['password' => '(new-app password)'], 'newValues' => ['password' => '(restored from old portal)', 'source' => 'LEGACY_CHECK_RESULTS', 'legacy' => "{$issue->legacy_table} #{$issue->legacy_id}"]]);

        return "Portal account #{$user->id} ({$user->email}) can sign in with their old portal password again.";
    }

    private function deleteAccount(int $userId, User $actor, Request $request): string
    {
        $user = User::query()->whereNull('deleted_at')->find($userId);
        if ($user === null) {
            throw new LegacyMigrationException('VALIDATION', "Portal account #$userId is already deleted.");
        }
        if ($user->id === $actor->id) {
            throw new LegacyMigrationException('VALIDATION', 'You cannot delete your own account.');
        }
        $this->refuseStaff($user);
        $email = $user->email;
        DB::table('students')->where('user_id', $userId)->update(['status' => 'WITHDRAWN']);
        $this->users->deleteUserAccount($user, $actor, $request);

        return "Portal account #$userId ($email) deleted (login removed, records kept).";
    }

    private function refuseStaff(User $user): void
    {
        $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)->pluck('roles.name')
            ->map(fn ($r) => strtolower((string) $r));
        if ($roles->intersect(self::STAFF_ROLES)->isNotEmpty()) {
            throw new LegacyMigrationException('VALIDATION', "Portal account #{$user->id} is a staff account ({$roles->implode(', ')}); staff are managed on the Users page.");
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private static function referencingColumns(string $table): array
    {
        return collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?',
            [$table]
        ))->map(fn ($r) => [(string) $r->t, (string) $r->c])->unique(fn ($r) => $r[0].'.'.$r[1])->values()->all();
    }
}
