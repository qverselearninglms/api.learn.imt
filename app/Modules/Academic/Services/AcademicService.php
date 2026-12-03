<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * academic_workflow.md. Only the "activate" transactions live here — the rest
 * of Academic's CRUD is thin enough to sit directly in its controllers.
 */
class AcademicService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * academic_workflow.md §1 "Activation Logic (Critical)" — only one
     * session can be active at a time, per Major-Program Scoping scope
     * (README.md §4.B): scoped to the SAME major_program_id, not globally.
     * A session with major_program_id = null (institution-wide, today's
     * default) only deactivates other null-scoped sessions — an
     * institution that never scopes a session to a major program sees
     * exactly today's behavior (one shared active session); one that does
     * gets an independently-activatable session per major program.
     */
    /**
     * @param ?int $movingOnFromSessionId Two-phase progression (2026-11-24): the
     *     session phase 1 ("open the next session") is moving students on from.
     *     That one session may still be running — it's deliberately switched off
     *     early, unlocked, so grading continues — so SESSION_STILL_RUNNING is not
     *     raised for it. Every other running session still blocks, and every
     *     other caller (null) keeps the 2026-10-29 rule unchanged.
     */
    public function activateSession(AcademicSession $session, User $actor, ?int $movingOnFromSessionId = null): AcademicSession
    {
        $old = ['isActive' => $session->is_active];

        // 2026-10-29: a session must finish before the next one starts, per
        // major program. Activating used to silently switch off a session
        // still running; now the running one must end first (shorten its end
        // date), and an already-ended session can't be activated.
        abort_if(
            ! $session->is_active && $session->end_date !== null && $session->end_date->isPast(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "SESSION_ENDED: {$session->name} ended on {$session->end_date->toDateString()} and can't be activated."
        );

        DB::transaction(function () use ($session, $movingOnFromSessionId) {
            $others = $this->sameScope(AcademicSession::query()->where('id', '!=', $session->id), $session->major_program_id)
                ->where('is_active', true)->lockForUpdate()->get();

            $running = $others->first(fn (AcademicSession $s) => $s->id !== $movingOnFromSessionId && ($s->end_date === null || ! $s->end_date->isPast()));
            abort_if(
                $running !== null,
                Response::HTTP_CONFLICT,
                "SESSION_STILL_RUNNING: {$running?->name} is still active until " . $running?->end_date?->toDateString()
                    . '. A session must finish before the next one starts — set its end date to today first.'
            );

            AcademicSession::query()->whereIn('id', $others->pluck('id'))->update(['is_active' => false]);
            $session->update(['is_active' => true]);

            // 2026-11-25: one active term per scope. The semesters of every other
            // session in this scope go off (the previous session's second
            // semester stayed active), and the session starts in its first
            // semester unless one of its own is already active.
            $this->deactivateSemestersOutside($session);
            if (! Semester::query()->where('academic_session_id', $session->id)->where('is_active', true)->exists()) {
                Semester::query()->where('academic_session_id', $session->id)->orderBy('start_date')->orderBy('id')->limit(1)->update(['is_active' => true]);
            }
        });

        $this->audit->log([
            'userId' => $actor->id,
            'action' => 'UPDATE',
            'entityType' => 'AcademicSession',
            'entityId' => $session->id,
            'oldValues' => $old,
            'newValues' => ['isActive' => true],
        ]);
        Log::info('Academic session activated', ['sessionId' => $session->id, 'actorId' => $actor->id]);

        return $session->fresh();
    }

    /**
     * academic_workflow.md §3 "The Active Concept" — the active semester must
     * belong to the active session, otherwise the "current learning period"
     * other modules (Enrollment, Course, Result) read is inconsistent with
     * the session Hostel/Payment are reading. Only the session's own semesters
     * may be activated while it's the active one.
     *
     * Major-Program Scoping (README.md §4.B): checks the semester's OWN
     * parent session's is_active flag directly rather than "the" globally
     * active session — once sessions can be independently active per major
     * program, there's no longer a single "the active session" to compare
     * against. Same reasoning for the deactivation query below: scoped to
     * sibling semesters within the same session, not every semester
     * globally, so activating a semester in one major program's session
     * never touches another major program's currently-active semester.
     */
    public function activateSemester(Semester $semester, User $actor): Semester
    {
        $parentSession = AcademicSession::query()->find($semester->academic_session_id);
        abort_if(
            $parentSession === null || ! $parentSession->is_active,
            Response::HTTP_BAD_REQUEST,
            'This semester\'s academic session must be the active session before the semester can be activated.'
        );

        $old = ['isActive' => $semester->is_active];

        DB::transaction(function () use ($semester, $parentSession) {
            // 2026-11-25: every other semester in the scope goes off, not only
            // this session's (the previous session's second semester stayed
            // active alongside the new session's first).
            Semester::query()
                ->whereIn('academic_session_id', $this->sameScope(AcademicSession::query(), $parentSession->major_program_id)->select('id'))
                ->where('id', '!=', $semester->id)
                ->update(['is_active' => false]);
            $semester->update(['is_active' => true]);
        });

        $this->audit->log([
            'userId' => $actor->id,
            'action' => 'UPDATE',
            'entityType' => 'Semester',
            'entityId' => $semester->id,
            'oldValues' => $old,
            'newValues' => ['isActive' => true],
        ]);
        Log::info('Semester activated', ['semesterId' => $semester->id, 'actorId' => $actor->id]);

        return $semester->fresh();
    }

    /** Switch a session off, with its semesters (2026-11-25: deactivating used to be silently ignored). */
    public function deactivateSession(AcademicSession $session, User $actor): AcademicSession
    {
        DB::transaction(function () use ($session) {
            $session->update(['is_active' => false]);
            Semester::query()->where('academic_session_id', $session->id)->update(['is_active' => false]);
        });
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'AcademicSession', 'entityId' => $session->id,
            'oldValues' => ['isActive' => true], 'newValues' => ['isActive' => false]]);

        return $session->fresh();
    }

    /** Switch a semester off (2026-11-25: deactivating used to be silently ignored). */
    public function deactivateSemester(Semester $semester, User $actor): Semester
    {
        $semester->update(['is_active' => false]);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Semester', 'entityId' => $semester->id,
            'oldValues' => ['isActive' => true], 'newValues' => ['isActive' => false]]);

        return $semester->fresh();
    }

    /** Every semester in $session's scope but outside $session goes off. */
    private function deactivateSemestersOutside(AcademicSession $session): void
    {
        Semester::query()
            ->whereIn('academic_session_id', $this->sameScope(AcademicSession::query()->where('id', '!=', $session->id), $session->major_program_id)->select('id'))
            ->where('is_active', true)
            ->update(['is_active' => false]);
    }

    /**
     * 2026-10-29: sessions in one scope must not overlap — one major
     * program's sessions run one after another. An institution-wide session
     * (major_program_id null) applies to every major program, so it can't
     * overlap any session at all.
     */
    public function assertNoOverlap(?int $majorProgramId, string $startDate, string $endDate, ?int $ignoreId = null): void
    {
        $query = AcademicSession::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('start_date', '<', $endDate)
            ->where('end_date', '>', $startDate);

        $clash = $this->sameScope($query, $majorProgramId)->orderBy('start_date')->first();

        abort_if(
            $clash !== null,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "SESSION_OVERLAP: these dates overlap {$clash?->name} ({$clash?->start_date?->toDateString()} to {$clash?->end_date?->toDateString()}). A session must finish before the next one starts."
        );
    }

    /** Sessions that can't run alongside one in $majorProgramId's scope: its own plus institution-wide; every session for an institution-wide one. */
    public function sameScope($query, ?int $majorProgramId)
    {
        return $majorProgramId === null
            ? $query
            : $query->where(fn ($q) => $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id'));
    }

    /**
     * The active session for a major program (2026-10-29): its own, else the
     * institution-wide one — never "the first active session", which with one
     * session per major program was an arbitrary program's.
     */
    public function getActiveSession(?int $majorProgramId = null): AcademicSession
    {
        $session = AcademicSession::activeFor($majorProgramId);
        abort_if($session === null, Response::HTTP_NOT_FOUND, 'No active academic session' . ($majorProgramId === null ? ' (choose a major program).' : ' for this major program.'));

        return $session;
    }

    /** The active semester of getActiveSession($majorProgramId). */
    public function getActiveSemester(?int $majorProgramId = null): Semester
    {
        $session = AcademicSession::activeFor($majorProgramId);
        $semester = $session === null ? null : Semester::query()->where('academic_session_id', $session->id)->where('is_active', true)->first();
        abort_if($semester === null, Response::HTTP_NOT_FOUND, 'No active semester' . ($majorProgramId === null ? ' (choose a major program).' : ' for this major program.'));

        return $semester;
    }

    /**
     * A11 "Backend Work Still Needed" (2026-09-14) — safe delete for an
     * unused session/semester. Rather than hand-maintain a list of every
     * table that stores a session_id/semester_id (which drifts as new
     * modules are added — course_offerings, admissions, invoices,
     * fee_types, admission_cycles, admission_program_choices,
     * moodle_sync_cohorts, admission_stage_progress, student_enrollments,
     * grades, cgpa_history, hostel_allocations, term_result_summaries,
     * academic_units all reference one or the other today), this reads
     * MySQL's own foreign-key catalog for every FK pointing at
     * ($referencedTable, id) and checks each referencing table for a
     * live row. Returns a "table (n)" list for a friendly 409 message;
     * empty means safe to delete.
     */
    private function findReferencingRows(string $referencedTable, int $id): array
    {
        return array_map(
            static fn (array $reference): string => "{$reference['table']} ({$reference['count']})",
            $this->findReferencingDetails($referencedTable, $id)
        );
    }

    /**
     * Read every live foreign-key reference so new dependent tables are
     * automatically included in the deletion safety check.
     *
     * @return array<int, array{table: string, column: string, count: int}>
     */
    private function findReferencingDetails(string $referencedTable, int $id): array
    {
        $fks = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE REFERENCED_TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
            [DB::connection()->getDatabaseName(), $referencedTable, 'id']
        );

        $blocking = [];
        foreach ($fks as $fk) {
            // A payment's session is worked out, not entered: it never blocks a
            // delete; the payment is placed again afterwards (2026-11-26).
            if ($referencedTable === 'academic_sessions' && $fk->TABLE_NAME === 'payments' && $fk->COLUMN_NAME === 'session_id') {
                continue;
            }
            $count = DB::table($fk->TABLE_NAME)->where($fk->COLUMN_NAME, $id)->count();
            if ($count > 0) {
                $blocking[] = [
                    'table' => $fk->TABLE_NAME,
                    'column' => $fk->COLUMN_NAME,
                    'count' => $count,
                ];
            }
        }

        return $blocking;
    }

    public function deleteSession(AcademicSession $session, User $actor): void
    {
        $blocking = $this->findReferencingRows('academic_sessions', $session->id);
        abort_if(
            $blocking !== [],
            Response::HTTP_CONFLICT,
            'SESSION_IN_USE: This academic session cannot be deleted because it is still referenced by: '.implode(', ', $blocking).'.'
        );

        $payments = $this->paymentsIn($session->id);
        $session->delete();
        $this->placePaymentsAgain($payments);

        $this->audit->log([
            'userId' => $actor->id,
            'action' => 'DELETE',
            'entityType' => 'AcademicSession',
            'entityId' => $session->id,
            'oldValues' => ['name' => $session->name, 'isActive' => $session->is_active],
        ]);
        Log::info('Academic session deleted', ['sessionId' => $session->id, 'actorId' => $actor->id]);
    }

    /**
     * Describe the safe choices before removing a session. Semester children
     * are handled by the selected mode; other referenced records remain blockers.
     *
     * @return array<string, mixed>
     */
    public function previewSessionDeletion(AcademicSession $session): array
    {
        $semesters = Semester::query()
            ->where('academic_session_id', $session->id)
            ->orderBy('id')
            ->get();
        $directDependencies = array_values(array_filter(
            $this->findReferencingDetails('academic_sessions', $session->id),
            static fn (array $ref): bool => $ref['table'] !== 'semesters'
        ));
        $semesterDependencies = [];
        foreach ($semesters as $semester) {
            foreach ($this->findReferencingDetails('semesters', $semester->id) as $reference) {
                $semesterDependencies[] = ['semester_id' => $semester->id] + $reference;
            }
        }

        $targets = AcademicSession::query()
            ->where('id', '!=', $session->id)
            ->where('major_program_id', $session->major_program_id)
            ->orderByDesc('start_date')
            ->get();

        $warnings = [
            'Deleting this session will also remove its semesters. Related records that still reference the session or semesters will block deletion.',
            'Reassigning semesters preserves their child records but moves them under the selected session.',
        ];
        if ($session->is_active || $session->isLocked()) {
            $warnings[] = 'This session is active or locked. Confirm the override before proceeding.';
        }
        if ($directDependencies !== []) {
            $warnings[] = 'Records still reference this session directly; those records must be resolved before deletion.';
        }
        if ($semesterDependencies !== []) {
            $warnings[] = 'Some semesters have dependent academic records. They can be reassigned, but cannot be deleted until those records are resolved.';
        }

        return [
            'session' => [
                'id' => $session->id,
                'name' => $session->name,
                'is_active' => (bool) $session->is_active,
                'start_date' => optional($session->start_date)?->toDateString(),
                'end_date' => optional($session->end_date)?->toDateString(),
                'major_program_id' => $session->major_program_id,
                'locked_at' => optional($session->locked_at)?->toISOString(),
            ],
            'semester_count' => $semesters->count(),
            'semesters' => $semesters->map(fn (Semester $semester) => [
                'id' => $semester->id,
                'name' => $semester->name,
                'is_active' => (bool) $semester->is_active,
                'academic_session_id' => $semester->academic_session_id,
                'locked_at' => optional($semester->locked_at)?->toISOString(),
            ])->all(),
            'delete_modes' => ['delete_semesters', 'reassign_semesters'],
            'reassign_targets' => $targets->map(fn (AcademicSession $target) => [
                'id' => $target->id,
                'name' => $target->name,
                'is_active' => (bool) $target->is_active,
                'major_program_id' => $target->major_program_id,
                'semester_count' => Semester::query()->where('academic_session_id', $target->id)->count(),
            ])->all(),
            'direct_dependencies' => $directDependencies,
            'semester_dependencies' => $semesterDependencies,
            'warnings' => $warnings,
        ];
    }

    /**
     * Delete a session and either delete its unused semesters or move them
     * intact. All validation and writes share one transaction so partial
     * hierarchy changes cannot escape if a child record blocks the operation.
     *
     * @return array<string, mixed>
     */
    public function deleteSessionWithSemesters(
        AcademicSession $session,
        User $actor,
        string $mode,
        ?int $targetSessionId,
        bool $force
    ): array {
        return DB::transaction(function () use ($session, $actor, $mode, $targetSessionId, $force): array {
            $current = AcademicSession::query()->lockForUpdate()->find($session->id);
            if ($current === null) {
                $this->throwDeletionError(Response::HTTP_NOT_FOUND, 'SESSION_NOT_FOUND', 'Academic session not found.');
            }

            if (! $force && ($current->is_active || $current->isLocked())) {
                $this->throwDeletionError(
                    Response::HTTP_CONFLICT,
                    'SESSION_LOCKED',
                    'This active or locked session requires an explicit force confirmation before deletion.'
                );
            }

            $semesters = Semester::query()
                ->where('academic_session_id', $current->id)
                ->lockForUpdate()
                ->get();
            if (! $force && $semesters->contains(fn (Semester $semester): bool => $semester->isLocked())) {
                $this->throwDeletionError(
                    Response::HTTP_CONFLICT,
                    'SESSION_LOCKED',
                    'This session contains locked semesters and requires an explicit force confirmation.'
                );
            }

            $target = null;
            if ($mode === 'reassign_semesters') {
                if ($targetSessionId === null) {
                    $this->throwDeletionError(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        'TARGET_SESSION_REQUIRED',
                        'A target session is required when reassigning semesters.'
                    );
                }
                $target = AcademicSession::query()->lockForUpdate()->find($targetSessionId);
                if ($target === null || $target->id === $current->id) {
                    $this->throwDeletionError(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        'INVALID_TARGET_SESSION',
                        'Selected target session is invalid or not available for reassignment.'
                    );
                }
                if ($target->major_program_id !== $current->major_program_id) {
                    $this->throwDeletionError(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        'TARGET_SESSION_SCOPE_MISMATCH',
                        'The target session belongs to a different major program and is not allowed here.'
                    );
                }
            }

            $directDependencies = array_values(array_filter(
                $this->findReferencingDetails('academic_sessions', $current->id),
                static fn (array $ref): bool => $ref['table'] !== 'semesters'
            ));
            if ($directDependencies !== []) {
                $this->throwDeletionError(
                    Response::HTTP_CONFLICT,
                    'DELETE_HAS_DEPENDENCIES',
                    'This operation would orphan active academic records and is not permitted.',
                    ['dependencies' => $directDependencies]
                );
            }

            $semesterIds = $semesters->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            if ($mode === 'delete_semesters') {
                $semesterDependencies = [];
                foreach ($semesterIds as $semesterId) {
                    foreach ($this->findReferencingDetails('semesters', $semesterId) as $reference) {
                        $semesterDependencies[] = ['semester_id' => $semesterId] + $reference;
                    }
                }
                if ($semesterDependencies !== []) {
                    $this->throwDeletionError(
                        Response::HTTP_CONFLICT,
                        'DELETE_HAS_DEPENDENCIES',
                        'This operation would orphan active academic records and is not permitted.',
                        ['dependencies' => $semesterDependencies]
                    );
                }
                Semester::query()->whereIn('id', $semesterIds)->delete();
            } else {
                $semesters->each(fn (Semester $semester) => $semester->update([
                    'academic_session_id' => $target->id,
                ]));
            }

            $sessionName = $current->name;
            $targetName = $target?->name;
            $payments = $this->paymentsIn($current->id);
            $current->delete();
            $this->placePaymentsAgain($payments);

            $this->audit->log([
                'userId' => $actor->id,
                'action' => 'DELETE',
                'entityType' => 'AcademicSession',
                'entityId' => $current->id,
                'oldValues' => [
                    'name' => $sessionName,
                    'mode' => $mode,
                    'targetSessionId' => $target?->id,
                    'semesterIds' => $semesterIds,
                ],
            ]);
            Log::info('Academic session deleted with semester strategy', [
                'sessionId' => $current->id,
                'mode' => $mode,
                'targetSessionId' => $target?->id,
                'actorId' => $actor->id,
            ]);

            return [
                'session_id' => $current->id,
                'deleted' => true,
                'mode' => $mode,
                'target_session_id' => $target?->id,
                'semester_count' => count($semesterIds),
                'reassigned_semester_ids' => $mode === 'reassign_semesters' ? $semesterIds : [],
                'deleted_semester_ids' => $mode === 'delete_semesters' ? $semesterIds : [],
                'message' => $mode === 'reassign_semesters'
                    ? "Academic session deleted and semesters reassigned to session {$targetName}."
                    : 'Academic session and its semesters deleted successfully.',
            ];
        });
    }

    /** @return list<int> payments placed in this session */
    private function paymentsIn(int $sessionId): array
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('payments', 'session_id')
            ? DB::table('payments')->where('session_id', $sessionId)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    /**
     * After a session is deleted, its payments go to the session their date
     * falls in now (an admin's choice of the deleted session is dropped too).
     *
     * @param  list<int>  $paymentIds
     */
    private function placePaymentsAgain(array $paymentIds): void
    {
        if ($paymentIds === []) {
            return;
        }
        $resolver = app(\App\Modules\Fee\Services\PaymentSessionResolver::class);
        $resolver->forget();
        foreach (\App\Models\Payment\Payment::query()->whereIn('id', $paymentIds)->get() as $payment) {
            [$sessionId, $source] = $resolver->resolve($payment);
            DB::table('payments')->where('id', $payment->id)->update(['session_id' => $sessionId, 'session_source' => $source]);
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    private function throwDeletionError(int $status, string $code, string $message, array $details = []): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $message,
            'error' => $code,
            ...$details,
        ], $status));
    }

    public function deleteSemester(Semester $semester, User $actor): void
    {
        $blocking = $this->findReferencingRows('semesters', $semester->id);
        abort_if(
            $blocking !== [],
            Response::HTTP_CONFLICT,
            'SEMESTER_IN_USE: This semester cannot be deleted because it is still referenced by: '.implode(', ', $blocking).'.'
        );

        $semester->delete();

        $this->audit->log([
            'userId' => $actor->id,
            'action' => 'DELETE',
            'entityType' => 'Semester',
            'entityId' => $semester->id,
            'oldValues' => ['name' => $semester->name, 'isActive' => $semester->is_active],
        ]);
        Log::info('Semester deleted', ['semesterId' => $semester->id, 'actorId' => $actor->id]);
    }
}
