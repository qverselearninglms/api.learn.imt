<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Admission\AdmissionStageProgress;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which active session an applicant's admission runs in (2026-10-28).
 *
 * Production had two active "2026/2027" sessions, one per major program, and
 * every admission path took "the first active session": choices were filed
 * under whichever came first, while the application form (correctly scoped
 * to the major program) found none and refused to submit with "No active
 * academic session found". Every admission path now asks this one place:
 *
 *  1. the session the applicant's choice is already filed under, while it
 *     still fits their major program (so nothing moves needlessly);
 *  2. otherwise their major program's own active session, else the
 *     institution-wide one (AcademicSession::activeFor()).
 *
 * The major program is the applied program's, else the chosen major
 * program, else the chosen program's own.
 */
class ApplicantSessionResolver
{
    public function sessionFor(int $userId, ?int $majorProgramId = null): ?AcademicSession
    {
        $choice = AdmissionProgramChoice::currentFor($userId);
        $majorProgramId ??= $this->majorProgramIdFor($userId, $choice);

        $current = $choice?->session;
        if ($current !== null && ($current->major_program_id === null || $majorProgramId === null || (int) $current->major_program_id === $majorProgramId)) {
            return $current;
        }

        return AcademicSession::activeFor($majorProgramId);
    }

    public function requireSessionFor(int $userId, ?int $majorProgramId = null): AcademicSession
    {
        $session = $this->sessionFor($userId, $majorProgramId);
        abort_if($session === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No active academic session is open for your programme yet. Please contact admissions.');

        return $session;
    }

    public function majorProgramIdFor(int $userId, ?AdmissionProgramChoice $choice = null): ?int
    {
        $applied = AdmissionApplication::query()->with('program')->where('user_id', $userId)->first()?->program?->major_program_id;
        if ($applied !== null) {
            return (int) $applied;
        }

        return ($choice ?? AdmissionProgramChoice::currentFor($userId))?->resolvedMajorProgramId();
    }

    /**
     * Upserts the applicant's single choice row in $session. A row still
     * filed under another active session is moved there, together with the
     * applicant's stage progress, never duplicated.
     */
    public function saveChoice(int $userId, AcademicSession $session, array $values): AdmissionProgramChoice
    {
        return DB::transaction(function () use ($userId, $session, $values): AdmissionProgramChoice {
            $current = AdmissionProgramChoice::currentFor($userId);
            $target = AdmissionProgramChoice::query()->where('user_id', $userId)->where('session_id', $session->id)->lockForUpdate()->first();

            if ($current !== null && $current->session_id !== $session->id) {
                $this->moveProgress($userId, (int) $current->session_id, $session->id);
                if ($target === null) {
                    $current->update(['session_id' => $session->id]);
                    $target = $current;
                } else {
                    // Keep what only the old row knew, then drop it.
                    foreach (['major_program_id', 'program_id', 'entry_mode', 'study_mode'] as $field) {
                        $values[$field] ??= $target->{$field} ?? $current->{$field};
                    }
                    $current->delete();
                }
            }

            if ($target === null) {
                return AdmissionProgramChoice::query()->create(['user_id' => $userId, 'session_id' => $session->id] + $values);
            }
            $target->update($values);

            return $target;
        });
    }

    private function moveProgress(int $userId, int $fromSessionId, int $toSessionId): void
    {
        $taken = AdmissionStageProgress::query()->where('user_id', $userId)->where('session_id', $toSessionId)->pluck('stage_key');
        AdmissionStageProgress::query()->where('user_id', $userId)->where('session_id', $fromSessionId)
            ->whereNotIn('stage_key', $taken)
            ->update(['session_id' => $toSessionId]);
    }
}
