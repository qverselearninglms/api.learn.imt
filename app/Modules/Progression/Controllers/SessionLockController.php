<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Progression\Exceptions\ProgressionException;
use App\Modules\Progression\Services\ReadinessService;
use App\Modules\Progression\Services\SessionTransitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session promotion (A47) §3-4, §7 — semester rollover and session close/activate.
 * Two-phase progression (2026-11-24): activate = phase 1 (move on, nothing frozen),
 * lock = phase 2 (finalize, strict readiness).
 */
class SessionLockController extends ProgressionBaseController
{
    public function __construct(
        private readonly ReadinessService $readiness,
        private readonly AuditService $audit,
        private readonly SessionTransitionService $transitions,
    ) {
    }

    public function semesterReadiness(Request $request, int $id): JsonResponse
    {
        $semester = Semester::query()->with('academicSession')->findOrFail($id);
        $user = $this->need($request, 'progression.readiness.view');
        $this->assertMajorProgramInScope($user, $semester->academicSession?->major_program_id);

        $working = $request->filled('major_program_id') ? (int) $request->query('major_program_id') : null;
        if ($working !== null) {
            $this->assertMajorProgramInScope($user, $working);
        }

        return response()->json(['data' => $this->readiness->semesterRollover($semester, $working)]);
    }

    public function lockSemester(Request $request, int $id): JsonResponse
    {
        /** @var Semester $semester */
        $semester = Semester::query()->with('academicSession')->findOrFail($id);
        $user = $this->need($request, 'progression.session.lock');
        $this->assertMajorProgramInScope($user, $semester->academicSession?->major_program_id);

        // B24.4 — locking an already-locked semester silently overwrote lockedAt with a fresh
        // timestamp on every call; a re-lock is now a no-op that returns the original lock.
        if (! $semester->isLocked()) {
            // Two-phase progression (2026-11-24) — phase 2a, "finalize a semester's results":
            // the rollover checklist is enforced here now (it used to be advisory only).
            $working = $request->filled('major_program_id') ? (int) $request->input('major_program_id') : null;
            if ($working !== null) {
                $this->assertMajorProgramInScope($user, $working);
            }
            $check = $this->readiness->semesterRollover($semester, $working);
            if (! $check['ready']) {
                throw ProgressionException::make('READINESS_FAILED', 'This semester\'s results are not ready to be finalized.', ['readiness' => $check]);
            }

            $semester->update(['locked_at' => now(), 'locked_by' => $user->id]);
            $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'Semester', 'entityId' => $semester->id, 'newValues' => ['locked_at' => $semester->locked_at]]);
        }

        return response()->json(['data' => ['id' => $semester->id, 'lockedAt' => $semester->locked_at?->toISOString(), 'lockedBy' => $semester->locked_by]]);
    }

    public function activateSemester(Request $request, int $id): JsonResponse
    {
        /** @var Semester $semester */
        $semester = Semester::query()->with('academicSession')->findOrFail($id);
        $user = $this->need($request, 'progression.session.lock');
        $majorProgramId = $semester->academicSession?->major_program_id;
        $this->assertMajorProgramInScope($user, $majorProgramId);

        \DB::transaction(function () use ($semester, $majorProgramId) {
            Semester::query()
                ->whereHas('academicSession', fn ($q) => $q->where('major_program_id', $majorProgramId))
                ->where('id', '!=', $semester->id)
                ->update(['is_active' => false]);
            $semester->update(['is_active' => true]);
        });

        // A48 (2026-09-25) — logged as a plain UPDATE before, which made
        // activation indistinguishable from any other field edit in the
        // audit viewer's own entityType filter.
        $this->audit->log(['userId' => $user->id, 'action' => 'ACTIVATE', 'entityType' => 'Semester', 'entityId' => $semester->id, 'newValues' => ['is_active' => true]]);

        // Two-phase progression (2026-11-24) — phase 1a: first -> second semester changes the
        // exam-clearance rule, so it's recomputed (and Moodle exam groups re-synced if enabled).
        $this->examClearance(fn ($d) => $d->afterSemesterActivated($semester->id, $majorProgramId !== null ? (int) $majorProgramId : null), ['semesterId' => $semester->id]);

        return response()->json(['data' => ['id' => $semester->id, 'isActive' => true]]);
    }

    public function sessionReadiness(Request $request, int $id): JsonResponse
    {
        /** @var AcademicSession $source */
        $source = AcademicSession::query()->findOrFail($id);
        $user = $this->need($request, 'progression.readiness.view');
        $this->assertMajorProgramInScope($user, $source->major_program_id);

        $target = $request->filled('target_session_id') ? AcademicSession::query()->find($request->integer('target_session_id')) : null;

        return response()->json(['data' => $this->readiness->sessionClose($source, $target)]);
    }

    public function lockSession(Request $request, int $id): JsonResponse
    {
        /** @var AcademicSession $session */
        $session = AcademicSession::query()->findOrFail($id);
        $user = $this->need($request, 'progression.session.lock');
        $this->assertMajorProgramInScope($user, $session->major_program_id);

        // B24.4 — same idempotency fix as lockSemester(); also guards against re-stamping every
        // semester's own lockedAt (which would otherwise unlock nothing but still look "re-locked").
        if (! $session->isLocked()) {
            \DB::transaction(function () use ($session, $user) {
                $session->update(['locked_at' => now(), 'locked_by' => $user->id]);
                $session->semesters()->update(['locked_at' => now(), 'locked_by' => $user->id]);
            });
            $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'AcademicSession', 'entityId' => $session->id, 'newValues' => ['locked_at' => $session->locked_at]]);
        }

        return response()->json(['data' => ['id' => $session->id, 'lockedAt' => $session->locked_at?->toISOString(), 'lockedBy' => $session->locked_by]]);
    }

    public function activateSession(Request $request, int $id): JsonResponse
    {
        /** @var AcademicSession $session */
        $session = AcademicSession::query()->with('majorProgram')->findOrFail($id);
        $user = $this->need($request, 'progression.session.lock');
        $this->assertMajorProgramInScope($user, $session->major_program_id);

        $firstSemester = $session->semesters()->orderBy('start_date')->first();
        // B25/brief item 9 — a SESSION-structured major program has no
        // semester for an admin to have created ahead of time; resolve (or
        // create) its one auto-managed semester now instead of refusing.
        if ($firstSemester === null && $session->majorProgram?->isSessionOnly()) {
            $firstSemester = app(\App\Modules\Academic\Services\SessionSemesterResolver::class)->forSession($session);
        }
        // Two-phase progression (2026-11-24) — phase 1b, "open the next session": with a
        // source_session_id, students move on provisionally while the source keeps grading.
        $data = $request->validate(['source_session_id' => ['sometimes', 'nullable', 'integer', 'exists:academic_sessions,id']]);
        $source = isset($data['source_session_id']) ? AcademicSession::query()->findOrFail((int) $data['source_session_id']) : null;
        if ($source !== null) {
            $this->assertMajorProgramInScope($user, $source->major_program_id);
        }

        if ($firstSemester === null && $source !== null) {
            // Report TARGET_NO_SEMESTERS in the readiness checklist's usual shape, not a bare 409.
            $check = $this->transitions->openReadiness($session, $source);
            if (! $check['ready']) {
                throw ProgressionException::make('READINESS_FAILED', 'The next session cannot be opened yet.', ['readiness' => \Illuminate\Support\Arr::only($check, ['ready', 'blockers', 'warnings'])]);
            }
        }
        abort_if($firstSemester === null, Response::HTTP_CONFLICT, 'This session has no semesters to activate.');

        $transition = null;
        if ($source !== null) {
            $transition = $this->transitions->open($session, $source, $firstSemester, $user)['transition'];
        } else {
            // 2026-10-29: the same rules as Academic Sessions — the major
            // program's running session must finish first, an ended one can't be
            // reactivated — instead of silently switching the running one off.
            // (The old `major_program_id = NULL` match also never touched an
            // institution-wide session.)
            $academic = app(\App\Modules\Academic\Services\AcademicService::class);
            \DB::transaction(function () use ($session, $firstSemester, $academic, $user) {
                $academic->activateSession($session, $user);
                Semester::query()
                    ->whereIn('academic_session_id', $academic->sameScope(AcademicSession::query(), $session->major_program_id)->select('id'))
                    ->where('id', '!=', $firstSemester->id)->update(['is_active' => false]);
                $firstSemester->update(['is_active' => true]);
            });
        }

        // Deferred: a 30k-student generation run must not block this request (QUEUE_CONNECTION=sync).
        $sessionId = $session->id;
        $actorId = $user->id;
        dispatch(static function () use ($sessionId, $actorId) {
            $session = AcademicSession::query()->find($sessionId);
            $actor = User::query()->find($actorId);
            if ($session !== null && $actor !== null) {
                app(\App\Modules\Progression\Services\SessionFeeGenerationService::class)->generateForActivatedSession($session, $actor);
            }
        })->afterResponse();

        // A48 (2026-09-25) — same reasoning as activateSemester() above.
        $this->audit->log(['userId' => $user->id, 'action' => 'ACTIVATE', 'entityType' => 'AcademicSession', 'entityId' => $session->id, 'newValues' => ['is_active' => true] + ($source !== null ? ['source_session_id' => $source->id] : [])]);

        // Exam clearance depends on the active semester, which this just changed.
        $majorProgramId = $session->major_program_id ?? $source?->major_program_id;
        $this->examClearance(fn ($d) => $d->afterSessionActivated($session->id, $majorProgramId !== null ? (int) $majorProgramId : null), ['sessionId' => $session->id]);

        return response()->json(['data' => [
            'id' => $session->id,
            'is_active' => true,
            'active_semester_id' => $firstSemester->id,
            'transition' => $transition?->load(['createdBy', 'sourceSession', 'targetSession'])->toApi(),
            // Kept for backward compatibility (API_CONTRACTS.md §1).
            'isActive' => true,
            'activeSemesterId' => $firstSemester->id,
        ]]);
    }

    /** GET /academic-sessions/{id}/open-readiness?source_session_id= — phase 1 structural checklist (never grades). */
    public function openReadiness(Request $request, int $id): JsonResponse
    {
        /** @var AcademicSession $target */
        $target = AcademicSession::query()->with('majorProgram')->findOrFail($id);
        $user = $this->need($request, 'progression.readiness.view');
        $this->assertMajorProgramInScope($user, $target->major_program_id);

        $data = $request->validate(['source_session_id' => ['required', 'integer', 'exists:academic_sessions,id']]);
        $source = AcademicSession::query()->findOrFail((int) $data['source_session_id']);
        $this->assertMajorProgramInScope($user, $source->major_program_id);

        return response()->json(['data' => $this->transitions->openReadiness($target, $source)]);
    }

    /** GET /session-transitions?major_program_id= — newest first. */
    public function transitions(Request $request): JsonResponse
    {
        $user = $this->need($request, 'progression.readiness.view');

        if ($request->filled('major_program_id')) {
            $majorProgramId = $request->integer('major_program_id');
            $this->assertMajorProgramInScope($user, $majorProgramId);
            $ids = [$majorProgramId];
        } else {
            $scope = $user->majorProgramScope();
            $ids = $scope === 'ALL' ? null : collect($scope)->pluck('id')->map(fn ($v) => (int) $v)->all();
        }

        return response()->json(['data' => $this->transitions->list($ids)->map(fn ($t) => $t->toApi())->values()->all()]);
    }

    /**
     * The exam-clearance module (owned separately) recomputes clearance after an
     * activation. It must never break activation: guarded for its absence, and any
     * failure is only logged.
     */
    private function examClearance(callable $call, array $context): void
    {
        $class = \App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher::class;
        if (! class_exists($class)) {
            return;
        }

        try {
            $call(app($class));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Exam clearance dispatch after activation failed', $context + ['error' => $e->getMessage()]);
        }
    }
}
