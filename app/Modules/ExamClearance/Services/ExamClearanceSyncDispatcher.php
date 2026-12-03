<?php

namespace App\Modules\ExamClearance\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Progression\PromotionPolicy;
use App\Models\User\Student;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The re-sync triggers of the Moodle exam lock (README "Moodle exam lock":
 * payment, override set/cleared, enrollment, semester/session activation).
 * Called from other modules' services, so every method is a cheap no-op
 * unless the relevant promotion policy has exam_lms_lock_enabled, defers the
 * Moodle work until after the HTTP response (dispatch()->afterResponse();
 * QUEUE_CONNECTION=sync in production, so there is no worker to queue to),
 * and never throws into the caller.
 */
class ExamClearanceSyncDispatcher
{
    public function __construct(private readonly ExamClearanceService $clearance)
    {
    }

    public function afterSemesterActivated(int $semesterId, ?int $majorProgramId): void
    {
        $this->guard('semester activation', ['semesterId' => $semesterId, 'majorProgramId' => $majorProgramId], function () use ($semesterId, $majorProgramId) {
            if (! $this->lockEnabledFor($majorProgramId)) {
                return;
            }
            $this->defer('semester activation', ['semesterId' => $semesterId, 'majorProgramId' => $majorProgramId],
                static fn () => app(ExamClearanceLmsSyncService::class)->syncSemester($semesterId, $majorProgramId));
        });
    }

    public function afterSessionActivated(int $sessionId, ?int $majorProgramId): void
    {
        $this->guard('session activation', ['sessionId' => $sessionId, 'majorProgramId' => $majorProgramId], function () use ($sessionId, $majorProgramId) {
            $majorProgramId ??= AcademicSession::query()->whereKey($sessionId)->value('major_program_id');
            if (! $this->lockEnabledFor($majorProgramId !== null ? (int) $majorProgramId : null)) {
                return;
            }
            $semesterId = Semester::query()->where('academic_session_id', $sessionId)->orderByDesc('is_active')->orderBy('start_date')->value('id');
            if ($semesterId === null) {
                return;
            }
            $this->afterSemesterActivated((int) $semesterId, $majorProgramId !== null ? (int) $majorProgramId : null);
        });
    }

    public function afterPayment(int $studentId): void
    {
        $this->guard('payment', ['studentId' => $studentId], function () use ($studentId) {
            if (! $this->lockEnabledForStudent($studentId)) {
                return;
            }
            $this->defer('payment', ['studentId' => $studentId],
                static fn () => app(ExamClearanceLmsSyncService::class)->syncStudent($studentId));
        });
    }

    public function afterEnrollment(int $studentId, int $offeringId): void
    {
        $this->guard('enrollment', ['studentId' => $studentId, 'offeringId' => $offeringId], function () use ($studentId, $offeringId) {
            if (! $this->lockEnabledForStudent($studentId)) {
                return;
            }
            $this->defer('enrollment', ['studentId' => $studentId, 'offeringId' => $offeringId],
                static fn () => app(ExamClearanceLmsSyncService::class)->syncStudent($studentId, null, $offeringId));
        });
    }

    public function afterOverrideChanged(int $studentId, int $semesterId): void
    {
        $this->guard('override change', ['studentId' => $studentId, 'semesterId' => $semesterId], function () use ($studentId, $semesterId) {
            if (! $this->lockEnabledForStudent($studentId)) {
                return;
            }
            $this->defer('override change', ['studentId' => $studentId, 'semesterId' => $semesterId],
                static fn () => app(ExamClearanceLmsSyncService::class)->syncStudent($studentId, $semesterId));
        });
    }

    /**
     * A known major program: its own policy. None (institution-wide
     * session): enabled when any major program turned the lock on — the
     * per-student lms_locked flag still applies each student's own policy.
     */
    public function lockEnabledFor(?int $majorProgramId): bool
    {
        if ($majorProgramId !== null) {
            return $this->clearance->policyFor($majorProgramId)['lms_lock'];
        }

        return Schema::hasColumn('promotion_policies', 'exam_lms_lock_enabled')
            && PromotionPolicy::query()->where('exam_lms_lock_enabled', true)->exists();
    }

    private function lockEnabledForStudent(int $studentId): bool
    {
        $student = Student::query()->with('program:id,major_program_id')->find($studentId);
        $majorProgramId = $student?->program?->major_program_id;

        return $majorProgramId !== null && $this->clearance->policyFor((int) $majorProgramId)['lms_lock'];
    }

    private function defer(string $trigger, array $context, Closure $work): void
    {
        dispatch(static function () use ($trigger, $context, $work) {
            try {
                $work();
            } catch (Throwable $e) {
                Log::warning("Exam clearance LMS sync after {$trigger} failed", $context + ['error' => $e->getMessage()]);
            }
        })->afterResponse();
    }

    private function guard(string $trigger, array $context, Closure $check): void
    {
        try {
            $check();
        } catch (Throwable $e) {
            Log::warning("Exam clearance LMS sync could not be scheduled after {$trigger}", $context + ['error' => $e->getMessage()]);
        }
    }
}
