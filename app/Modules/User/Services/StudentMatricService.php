<?php

namespace App\Modules\User\Services;

use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Correct a student's matric number (2026-11-29). The old portal had two reg
 * numbers for some students; the matric number is also their portal
 * username and, for migrated students, their Moodle username. Moodle is
 * renamed first; if that fails nothing changes. The old number is kept as
 * old_reg_number when that is empty. Sign-in to Moodle from the portal is by
 * account id, so it keeps working.
 */
class StudentMatricService
{
    public function __construct(
        private readonly MoodleApiClient $moodle,
        private readonly AuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function change(Student $student, string $matric, bool $updateMoodle, User $actor): array
    {
        $new = trim($matric);
        $old = (string) $student->matric_number;
        $same = strcasecmp($new, $old) === 0;
        abort_if($same && ! $updateMoodle, Response::HTTP_UNPROCESSABLE_ENTITY, "The matric number is already $new.");
        abort_if(Student::query()->where('matric_number', $new)->where('id', '!=', $student->id)->exists(),
            Response::HTTP_UNPROCESSABLE_ENTITY, "Matric number $new is already someone else's.");

        $user = $student->user;
        $username = Str::lower($new);
        $notes = [];
        $renameUser = $user !== null && Str::lower((string) $user->username) !== $username
            && in_array(Str::lower((string) $user->username), ['', Str::lower($old), Str::lower((string) $student->old_reg_number)], true);
        if ($renameUser && User::query()->where('id', '!=', $user->id)->whereRaw('LOWER(username) = ?', [$username])->exists()) {
            $renameUser = false;
            $notes[] = "Portal username $username belongs to another account, so the portal username was left as it is.";
        }

        $moodle = $updateMoodle && $user !== null ? $this->renameInMoodle($user, $username) : null;

        DB::transaction(function () use ($student, $user, $new, $old, $same, $renameUser, $username, $moodle) {
            if (! $same) {
                $student->forceFill(['matric_number' => $new, 'old_reg_number' => $student->old_reg_number ?: $old])->save();
                if (Schema::hasColumn('admissions', 'matric_number')) {
                    DB::table('admissions')->where('matric_number', $old)->update(['matric_number' => $new, 'updated_at' => now()]);
                }
            }
            if ($renameUser) {
                $user->forceFill(['username' => $username])->save();
            }
            if (($moodle['moodleUserId'] ?? null) !== null) {
                MoodleSyncUser::query()->where('user_id', $user->id)->update(['moodle_username' => $username, 'updated_at' => now()]);
            }
        });

        $this->audit->log(['userId' => $actor->id, 'action' => 'CHANGE_MATRIC_NUMBER', 'entityType' => 'Student', 'entityId' => $student->id,
            'oldValues' => ['matricNumber' => $old, 'username' => $user?->getOriginal('username')], 'newValues' => ['matricNumber' => $new, 'usernameChanged' => $renameUser, 'moodle' => $moodle]]);

        return [
            'studentId' => $student->id, 'matricNumber' => $new, 'previous' => $old,
            'portalUsername' => $renameUser ? $username : $user?->username,
            'moodle' => $moodle, 'notes' => $notes,
        ];
    }

    /** @return array<string, mixed> */
    private function renameInMoodle(User $user, string $username): array
    {
        try {
            $mapping = MoodleSyncUser::query()->where('user_id', $user->id)->first();
            $id = $mapping?->moodle_user_id;
            if ($id === null && $user->email) {
                $id = $this->moodle->getUsersByField('email', [$user->email])[0]['id'] ?? null;
            }
            if ($id === null) {
                return ['skipped' => 'No Moodle account for this student (not linked, none with their email); nothing to rename in Moodle.'];
            }
            $current = $this->moodle->getUsersByField('id', [(int) $id])[0]['username'] ?? $mapping?->moodle_username;
            $taken = $this->moodle->getUsersByField('username', [$username])[0]['id'] ?? null;
        } catch (Throwable $e) {
            abort(Response::HTTP_BAD_GATEWAY, 'Moodle could not be reached: '.$e->getMessage().' Nothing was changed.');
        }
        abort_if($taken !== null && (int) $taken !== (int) $id, Response::HTTP_CONFLICT,
            "Moodle username $username is already used by another Moodle account (#$taken). Nothing was changed.");
        if ($taken === null) {
            try {
                $this->moodle->updateUsers([['id' => (int) $id, 'username' => $username]]);
            } catch (Throwable $e) {
                abort(Response::HTTP_BAD_GATEWAY, 'Moodle did not rename the account: '.$e->getMessage().' Nothing was changed.');
            }
        }

        return ['moodleUserId' => (int) $id, 'from' => $current, 'to' => $username, 'renamed' => $taken === null];
    }
}
