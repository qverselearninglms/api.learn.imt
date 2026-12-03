<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\Offerings;
use App\Modules\LegacyMigration\Support\RunContext;
use App\Modules\LegacyMigration\Support\StepBlockedException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 10 - links migrated people and courses to the Moodle accounts and
 * courses the old portal already created, so the app never creates a
 * duplicate Moodle account (and its welcome email) for them.
 *
 * READ-ONLY on Moodle: it reads mdl_user / mdl_course over the `moodle`
 * connection and writes only this app's moodle_sync_users /
 * moodle_sync_courses. The old portal's Moodle username was the reg number.
 */
class MoodleLinksStep extends Step
{
    public function key(): string
    {
        return 'moodle_links';
    }

    public function title(): string
    {
        return 'Link Moodle accounts';
    }

    public function description(): string
    {
        return 'Finds each migrated person\'s existing Moodle account (by reg number, then email) and each course\'s existing Moodle course (by short name), and records the links. Reads Moodle only; nothing is created or changed in Moodle. Turn Moodle auto-sync back on after this step.';
    }

    public function legacyTables(): array
    {
        return [];
    }

    public function legacyCount(ConnectionInterface $legacy): ?int
    {
        return DB::table('legacy_id_map')->where('entity', 'user')->distinct()->count('new_id')
            + DB::table('legacy_id_map')->where('entity', 'course')->count();
    }

    public function entities(): array
    {
        return ['moodle_user', 'moodle_course'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        try {
            $moodle = DB::connection('moodle');
            $moodle->getPdo();
        } catch (Throwable $e) {
            throw new StepBlockedException('Cannot connect to the Moodle database (MOODLE_DB_*): ' . $e->getMessage());
        }

        $this->users($ctx, $moodle);
        $this->courses($ctx, $lookups, $moodle);
    }

    private function users(RunContext $ctx, ConnectionInterface $moodle): void
    {
        $userIds = DB::table('legacy_id_map')->where('entity', 'user')->distinct()->orderBy('new_id')->pluck('new_id');
        $limit = $ctx->limit();
        if ($limit !== null) {
            $userIds = $userIds->take($limit);
        }
        $ctx->setTotal($userIds->count(), 'Moodle accounts');
        $ctx->line('Moodle accounts: ' . $userIds->count() . ' migrated people to link.');

        foreach ($userIds->chunk(500) as $chunk) {
            // Deleted accounts (e.g. a test login removed from an issue) are not linked or reported.
            $users = DB::table('users')->whereIn('id', $chunk)->whereNull('deleted_at')->get(['id', 'username', 'email'])->keyBy('id');
            $sources = self::oldSources('user', 'users', $chunk->all());
            $linked = DB::table('moodle_sync_users')->whereIn('user_id', $chunk)->pluck('user_id')->flip();
            $roles = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereIn('user_roles.user_id', $chunk)->get(['user_roles.user_id', 'roles.name'])->groupBy('user_id');

            foreach ($chunk as $userId) {
                $ctx->tick();
                if ($linked->has($userId)) {
                    $ctx->skip('moodle_user', 'Already linked to a Moodle account.');
                    continue;
                }
                $user = $users->get($userId);
                if ($user === null) {
                    continue;
                }
                $names = collect($roles->get($userId, []))->pluck('name');
                $role = match (true) {
                    $names->contains('student') => 'student',
                    $names->contains('tutor') => 'editingteacher',
                    $names->contains('applicant') => null,
                    default => 'manager',
                };
                if ($role === null) {
                    continue;   // applicants have no Moodle account yet; the app creates it when they become students
                }

                $mdl = $moodle->table('user')->where('deleted', 0)->where('username', Str::lower($user->username))->first(['id', 'username'])
                    ?? (! str_ends_with($user->email, '@' . config('legacy_migration.placeholder_email_domain'))
                        ? $moodle->table('user')->where('deleted', 0)->whereRaw('LOWER(email) = ?', [Str::lower($user->email)])->orderBy('id')->first(['id', 'username'])
                        : null);
                // The issue is filed against the person's OLD record (found in the
                // id map), not the new user id: "users #41" read in the old
                // portal is someone else, so the issue showed another
                // person's name and email (found 2026-11-17).
                [$oldTable, $oldId] = $sources[$userId] ?? [null, null];
                $who = ['newUserId' => (int) $userId, 'username' => $user->username, 'email' => $user->email];
                if ($mdl === null) {
                    $ctx->issue($role === 'student' ? 'warning' : 'info', 'NO_MOODLE_ACCOUNT', 'moodle_user', $oldTable, $oldId,
                        "No Moodle account with username {$user->username} or email {$user->email} (portal user #$userId, ".($role === 'student' ? 'student' : ($role === 'editingteacher' ? 'tutor' : 'staff')).'). '
                        .($role === 'student' ? 'LMS Sync > Users > push creates it.' : 'Staff only need one if they use the LMS; LMS Sync > Users > push creates it.'), $who);
                    $ctx->skip('moodle_user', 'No Moodle account with the same username or email; Moodle sync will create one.');
                    continue;
                }
                $holder = DB::table('moodle_sync_users')->where('moodle_user_id', $mdl->id)->value('user_id');
                if ($holder !== null) {
                    $ctx->error('MOODLE_ACCOUNT_SHARED', 'moodle_user', $oldTable, $oldId, "Moodle account #{$mdl->id} ({$mdl->username}) is already linked to portal user #$holder, so it can't also be linked to portal user #$userId ({$user->email}).", $who + ['moodleUserId' => $mdl->id, 'linkedUserId' => $holder]);
                    $ctx->count('moodle_user', 'failed');
                    continue;
                }

                $ctx->atomic('moodle_user', $oldTable ?? 'portal_user', $oldId ?? $userId, function () use ($ctx, $userId, $mdl, $role) {
                    $ctx->insert('moodle_sync_users', [
                        'user_id' => $userId,
                        'moodle_user_id' => $mdl->id,
                        'moodle_username' => mb_substr($mdl->username, 0, 100),
                        'moodle_role' => $role,
                        'sync_status' => 'SYNCED',
                        'sync_direction' => 'PULL',
                        'created_in_moodle' => false,
                        'last_sync_at' => now(),
                    ]);
                    $ctx->count('moodle_user', 'created');
                });
            }
        }
        $ctx->checkpoint();
    }

    private function courses(RunContext $ctx, Lookups $lookups, ConnectionInterface $moodle): void
    {
        $current = $ctx->currentSession();
        $sessionId = $lookups->sessionId($current);
        $courseIds = DB::table('legacy_id_map')->where('entity', 'course')->distinct()->pluck('new_id');
        $ctx->setTotal($courseIds->count(), 'Moodle courses');
        $ctx->line('Moodle courses: ' . $courseIds->count() . " courses to link (offerings of $current).");

        $courseSources = self::oldSources('course', 'courses', $courseIds->all());
        foreach (DB::table('courses')->whereIn('id', $courseIds)->get(['id', 'code', 'curriculum_semester']) as $course) {
            $ctx->tick();
            [$oldTable, $oldId] = $courseSources[$course->id] ?? [null, null];
            $compact = str_replace(' ', '', Str::upper($course->code));
            $mdl = $moodle->table('course')
                ->where(fn ($q) => $q->whereRaw('UPPER(shortname) = ?', [Str::upper($course->code)])
                    ->orWhereRaw("REPLACE(UPPER(shortname), ' ', '') = ?", [$compact]))
                ->orderByDesc('id')->first(['id', 'shortname', 'fullname', 'category']);
            if ($mdl === null) {
                $ctx->info('NO_MOODLE_COURSE', 'moodle_course', $oldTable, $oldId, "No Moodle course with short name {$course->code} (portal course #{$course->id}). Check it on LMS Sync > Courses > Courses vs LMS.", ['courseId' => (int) $course->id]);
                $ctx->skip('moodle_course', 'No Moodle course with the same short name as the course code.');
                continue;
            }
            if (DB::table('moodle_sync_courses')->where('moodle_course_id', $mdl->id)->exists()) {
                $ctx->skip('moodle_course', 'The matching Moodle course is already linked to another offering.');
                continue;
            }
            $semesterId = $lookups->semesterId($sessionId, (int) ($course->curriculum_semester ?: 1));
            if ($sessionId === null || $semesterId === null) {
                $ctx->error('SESSION_NOT_MIGRATED', 'moodle_course', $oldTable, $oldId, "The current session $current was not migrated.");
                break;
            }

            $ctx->atomic('moodle_course', $oldTable ?? 'portal_course', $oldId ?? $course->id, function () use ($ctx, $course, $sessionId, $semesterId, $mdl) {
                $offeringId = Offerings::ensure($ctx, (int) $course->id, $sessionId, $semesterId, 'OPEN');
                if ($offeringId > 0 && DB::table('moodle_sync_courses')->where('course_offering_id', $offeringId)->exists()) {
                    $ctx->skip('moodle_course', 'This course offering is already linked to a Moodle course.');

                    return;
                }
                $ctx->insert('moodle_sync_courses', [
                    'course_offering_id' => $offeringId,
                    'moodle_course_id' => $mdl->id,
                    'moodle_category_id' => $mdl->category,
                    'moodle_short_name' => mb_substr($mdl->shortname, 0, 100),
                    'moodle_full_name' => mb_substr($mdl->fullname, 0, 255),
                    'sync_status' => 'SYNCED',
                    'sync_direction' => 'PULL',
                    'created_in_moodle' => false,
                    'last_sync_at' => now(),
                ]);
                $ctx->count('moodle_course', 'created');
            });
        }
        $ctx->checkpoint();
    }

    /**
     * New id => [old table, old id] from the id map, preferring the person's
     * own record (users, then admins, then application_payments).
     *
     * @param list<int> $newIds
     * @return array<int, array{0: string, 1: string}>
     */
    private static function oldSources(string $entity, string $newTable, array $newIds): array
    {
        $rank = ['users' => 0, 'admins' => 1, 'application_payments' => 2, 'courses' => 0];
        $out = [];
        foreach (DB::table('legacy_id_map')->where('entity', $entity)->where('new_table', $newTable)->whereIn('new_id', $newIds)
            ->get(['legacy_table', 'legacy_id', 'new_id']) as $r) {
            $cur = $out[(int) $r->new_id] ?? null;
            if ($cur === null || ($rank[$r->legacy_table] ?? 9) < ($rank[$cur[0]] ?? 9)) {
                $out[(int) $r->new_id] = [(string) $r->legacy_table, (string) $r->legacy_id];
            }
        }

        return $out;
    }
}
