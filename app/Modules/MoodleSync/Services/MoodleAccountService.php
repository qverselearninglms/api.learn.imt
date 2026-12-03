<?php

namespace App\Modules\MoodleSync\Services;

use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A person's Moodle account (2026-11-25): the account the portal enrols
 * them into, next to every Moodle account with their email or portal id
 * number, so duplicates show; and relinking them to the right one. The
 * portal's single sign-on logs a person into the Moodle account whose id
 * number is their portal user id (auth_userkey), and enrols the account
 * in moodle_sync_users; if those differ, they land in an account with no
 * courses.
 */
class MoodleAccountService
{
    public function __construct(
        private readonly MoodleDbReader $moodleDb,
        private readonly MoodleApiClient $api,
        private readonly MoodleSyncService $sync,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function check(string $search): array
    {
        $term = trim($search);
        abort_if($term === '', Response::HTTP_UNPROCESSABLE_ENTITY, 'Enter an email, username or matric number.');
        $user = User::query()->whereRaw('LOWER(email) = ?', [Str::lower($term)])->first()
            ?? User::query()->whereRaw('LOWER(username) = ?', [Str::lower($term)])->first()
            ?? Student::query()->whereRaw('LOWER(matric_number) = ?', [Str::lower($term)])->first()?->user;
        abort_if($user === null, Response::HTTP_NOT_FOUND, "No portal account matches \"$term\".");

        return $this->forUser($user);
    }

    /** @return array<string, mixed> */
    public function forUser(User $user): array
    {
        $link = MoodleSyncUser::query()->where('user_id', $user->id)->first();
        $linkedId = $link?->moodle_user_id !== null ? (int) $link->moodle_user_id : null;

        $rows = $this->moodleDb->table('user')
            ->where(fn ($q) => $q->whereRaw('LOWER(email) = ?', [Str::lower((string) $user->email)])
                ->orWhere('idnumber', (string) $user->id)
                ->when($linkedId !== null, fn ($w) => $w->orWhere('id', $linkedId)))
            ->orderBy('id')
            ->get(['id', 'username', 'email', 'idnumber', 'auth', 'firstname', 'lastname', 'deleted', 'suspended', 'lastaccess']);

        $accounts = $rows->map(function ($r) use ($user, $linkedId) {
            $courses = (int) $this->moodleDb->table('user_enrolments')->where('userid', $r->id)->count();
            $holder = MoodleSyncUser::query()->where('moodle_user_id', $r->id)->where('user_id', '!=', $user->id)->value('user_id');

            return [
                'moodleUserId' => (int) $r->id,
                'username' => $r->username,
                'email' => $r->email,
                'idnumber' => $r->idnumber,
                'name' => trim($r->firstname.' '.$r->lastname),
                'auth' => $r->auth,
                'deleted' => (bool) $r->deleted,
                'suspended' => (bool) $r->suspended,
                'lastAccess' => (int) $r->lastaccess > 0 ? \Illuminate\Support\Carbon::createFromTimestamp((int) $r->lastaccess)->toIso8601String() : null,
                'courses' => $courses,
                'linked' => $linkedId === (int) $r->id,
                'signsInHere' => (string) $r->idnumber === (string) $user->id && ! $r->deleted,
                'linkedToOtherPortalUser' => $holder !== null ? (int) $holder : null,
            ];
        })->values();

        $live = $accounts->where('deleted', false);
        $signsIn = $live->firstWhere('signsInHere', true);
        $problems = [];
        if ($linkedId === null) {
            $problems[] = 'No Moodle account is linked yet: one is made when they open the LMS from the portal.';
        } elseif ($accounts->firstWhere('moodleUserId', $linkedId) === null || ($accounts->firstWhere('moodleUserId', $linkedId)['deleted'] ?? false)) {
            $problems[] = "The linked Moodle account (#$linkedId) no longer exists in Moodle.";
        }
        if ($live->count() > 1) {
            $problems[] = $live->count().' Moodle accounts have this email or id number: courses may be on one account while the person signs in to another.';
        }
        if ($signsIn !== null && $linkedId !== null && $signsIn['moodleUserId'] !== $linkedId) {
            $problems[] = "Single sign-on logs them into Moodle account #{$signsIn['moodleUserId']}, but courses are enrolled on #$linkedId.";
        }

        return [
            'user' => ['id' => $user->id, 'name' => trim($user->first_name.' '.$user->last_name), 'email' => $user->email,
                'matricNumber' => Student::query()->where('user_id', $user->id)->value('matric_number')],
            'linkedMoodleUserId' => $linkedId,
            'accounts' => $accounts->all(),
            'problems' => $problems,
        ];
    }

    /**
     * Link the person to Moodle account $moodleUserId: their courses are
     * enrolled there and single sign-on logs them in there (its id number
     * becomes their portal user id; another of their accounts holding that
     * id number has it cleared). Their registered courses are sent again.
     *
     * @return array<string, mixed> forUser() after the change, with what was pushed
     */
    public function relink(User $user, int $moodleUserId, User $actor): array
    {
        $target = $this->moodleDb->table('user')->where('id', $moodleUserId)->first(['id', 'username', 'email', 'idnumber', 'deleted']);
        abort_if($target === null || (bool) $target->deleted, Response::HTTP_UNPROCESSABLE_ENTITY, "Moodle account #$moodleUserId does not exist.");
        $holder = MoodleSyncUser::query()->where('moodle_user_id', $moodleUserId)->where('user_id', '!=', $user->id)->value('user_id');
        abort_if($holder !== null, Response::HTTP_CONFLICT, "Moodle account #$moodleUserId is linked to another portal user (#$holder).");

        $link = MoodleSyncUser::query()->firstOrNew(['user_id' => $user->id]);
        $old = $link->exists ? (int) $link->moodle_user_id : null;

        // Single sign-on finds the account by id number: only the chosen one may hold it.
        $others = $this->moodleDb->table('user')->where('idnumber', (string) $user->id)->where('id', '!=', $moodleUserId)->where('deleted', 0)->pluck('id');
        $updates = $others->map(fn ($id) => ['id' => (int) $id, 'idnumber' => ''])->all();
        if ((string) $target->idnumber !== (string) $user->id) {
            $updates[] = ['id' => $moodleUserId, 'idnumber' => (string) $user->id];
        }
        if ($updates !== []) {
            $this->api->updateUsers($updates);
        }

        DB::transaction(function () use ($link, $user, $moodleUserId, $target, $old, $actor) {
            $link->fill([
                'moodle_user_id' => $moodleUserId,
                'moodle_username' => (string) $target->username,
                'moodle_role' => $link->moodle_role ?: (Student::query()->where('user_id', $user->id)->exists() ? 'student' : 'teacher'),
                'sync_status' => 'SYNCED',
                'sync_direction' => $link->sync_direction ?: 'PUSH',
                'sync_error' => null,
                'last_sync_at' => now(),
            ])->save();
            // Enrolments made on the old account are sent again to the new one.
            MoodleSyncEnrollment::query()->where('moodle_sync_user_id', $link->id)->update(['sync_status' => 'PENDING', 'sync_error' => null]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'MoodleSyncUser', 'entityId' => $link->id,
                'oldValues' => ['moodleUserId' => $old], 'newValues' => ['moodleUserId' => $moodleUserId, 'reason' => 'Relinked to the right Moodle account']]);
        });

        $pushed = ['pushed' => 0, 'errors' => []];
        $student = Student::query()->where('user_id', $user->id)->first();
        if ($student !== null) {
            try {
                $pushed = $this->sync->ensureStudentInMoodle($student);
            } catch (Throwable $e) {
                Log::warning('Re-sending enrolments after relink failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
                $pushed['errors'][] = $e->getMessage();
            }
        }

        return $this->forUser($user->fresh()) + ['pushed' => $pushed];
    }
}
