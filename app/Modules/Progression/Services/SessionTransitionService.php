<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Academic\Semester;
use App\Models\Progression\SessionTransition;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Modules\Academic\Services\AcademicService;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Progression\Exceptions\ProgressionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Two-phase progression (2026-11-24, docs/two-phase-progression/README.md §1b)
 * — phase 1, "move on": open the next session while lecturers are still
 * grading the previous one. Nothing is checked against grades and nothing is
 * frozen. Every student with an OPEN source standing gets a PROVISIONAL OPEN
 * target standing at their provisional next level, and students.current_level_id
 * follows it so registration and fees work at that level; phase 2 (the
 * promotion run's commit) later confirms or corrects it.
 */
class SessionTransitionService
{
    private const EXCLUDED_STATUSES = ['WITHDRAWN', 'GRADUATED'];
    private const CHUNK = 500;

    public function __construct(
        private readonly ReadinessService $readiness,
        private readonly AcademicService $academic,
        private readonly AuditService $audit,
    ) {
    }

    /** The major program whose students move: the target session's own, else the source's (null = institution-wide). */
    public function majorProgramIdFor(AcademicSession $target, AcademicSession $source): ?int
    {
        $id = $target->major_program_id ?? $source->major_program_id;

        return $id !== null ? (int) $id : null;
    }

    public function find(AcademicSession $source, AcademicSession $target): ?SessionTransition
    {
        return SessionTransition::query()->where('source_session_id', $source->id)->where('target_session_id', $target->id)->first();
    }

    /** OPEN standings in the source session of every student phase 1 moves on. */
    public function candidates(AcademicSession $source, ?int $majorProgramId): Builder
    {
        return StudentSessionStanding::query()
            ->where('academic_session_id', $source->id)
            ->where('state', 'OPEN')
            ->whereHas('student', function ($q) use ($majorProgramId) {
                $q->whereNotIn('status', self::EXCLUDED_STATUSES);
                if ($majorProgramId !== null) {
                    $q->whereHas('program', fn ($qq) => $qq->where('major_program_id', $majorProgramId));
                }
            });
    }

    /** GET /academic-sessions/{id}/open-readiness — API_CONTRACTS.md §1. */
    public function openReadiness(AcademicSession $target, AcademicSession $source): array
    {
        $majorProgramId = $this->majorProgramIdFor($target, $source);
        $transition = $this->find($source, $target);
        $check = $this->readiness->sessionOpen($target, $source, $majorProgramId, $transition !== null);

        $toMove = $this->candidates($source, $majorProgramId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_session_standings as t')
                ->whereColumn('t.student_id', 'student_session_standings.student_id')
                ->where('t.academic_session_id', $target->id))
            ->count();

        return $check + [
            'source_session' => ['id' => $source->id, 'name' => $source->name, 'is_active' => (bool) $source->is_active],
            'target_session' => ['id' => $target->id, 'name' => $target->name, 'is_active' => (bool) $target->is_active],
            'students_to_move' => $toMove,
            'transition' => $transition?->load(['createdBy', 'sourceSession', 'targetSession'])->toApi(),
        ];
    }

    /**
     * POST /academic-sessions/{id}/activate with source_session_id. One
     * transaction: source off (NOT locked), target + its first semester on,
     * provisional target standings + level move, transition row. Idempotent: an
     * existing target standing is never overwritten, so a re-run only tops up
     * students who were added to the source session since.
     *
     * @return array{session: AcademicSession, semester: Semester, transition: SessionTransition}
     */
    public function open(AcademicSession $target, AcademicSession $source, Semester $firstSemester, User $actor): array
    {
        $majorProgramId = $this->majorProgramIdFor($target, $source);
        $existing = $this->find($source, $target);

        $check = $this->readiness->sessionOpen($target, $source, $majorProgramId, $existing !== null);
        if (! $check['ready']) {
            throw ProgressionException::make('READINESS_FAILED', 'The next session cannot be opened yet.', ['readiness' => $check]);
        }

        $sourceWasActive = (bool) $source->is_active;

        $transition = DB::transaction(function () use ($target, $source, $firstSemester, $actor, $majorProgramId, $existing) {
            // 1. Source switched off early — never locked: grading/publishing of it continue.
            $source->update(['is_active' => false]);

            // 2. Target + its first semester on. The academic module's "the running session must
            //    end first" rule is bypassed for the named source only.
            $this->academic->activateSession($target, $actor, $source->id);
            Semester::query()
                ->whereIn('academic_session_id', $this->academic->sameScope(AcademicSession::query(), $target->major_program_id)->select('id'))
                ->where('id', '!=', $firstSemester->id)->update(['is_active' => false]);
            $firstSemester->update(['is_active' => true]);

            // 3. Provisional promotion.
            [$created, $skipped] = $this->createProvisionalStandings($source, $target, $majorProgramId);

            // 4. The transition record (topped up on a re-run).
            if ($existing !== null) {
                $existing->update([
                    'provisional_count' => $existing->provisional_count + $created,
                    'skipped_count' => $skipped,
                ]);

                return $existing->fresh();
            }

            return SessionTransition::query()->create([
                'major_program_id' => $majorProgramId,
                'source_session_id' => $source->id,
                'target_session_id' => $target->id,
                'provisional_count' => $created,
                'skipped_count' => $skipped,
                'created_by' => $actor->id,
            ]);
        });

        $this->audit->log([
            'userId' => $actor->id,
            'action' => $existing !== null ? 'UPDATE' : 'CREATE',
            'entityType' => 'SessionTransition',
            'entityId' => $transition->id,
            'newValues' => [
                'source_session_id' => $source->id, 'target_session_id' => $target->id,
                'provisional_count' => $transition->provisional_count, 'skipped_count' => $transition->skipped_count,
            ],
        ]);
        if ($sourceWasActive) {
            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'AcademicSession', 'entityId' => $source->id, 'oldValues' => ['is_active' => true], 'newValues' => ['is_active' => false, 'reason' => 'moved on to ' . $target->name]]);
        }

        return ['session' => $target->fresh(), 'semester' => $firstSemester->fresh(), 'transition' => $transition];
    }

    /** @return array{0: int, 1: int} [created, skipped] */
    private function createProvisionalStandings(AcademicSession $source, AcademicSession $target, ?int $majorProgramId): array
    {
        $levels = Level::query()->orderBy('numeric_value')->get(['id', 'numeric_value']);
        $created = 0;
        $skipped = 0;

        // 2026-11-28: students admitted or migrated after the one-time
        // backfill have no record in the source session and were never
        // moved. They get one at their current level first (new entrants to
        // the target session are left alone).
        app(SourceStandingService::class)->create($source, $target, $majorProgramId);

        // Students excluded by status still have an OPEN source standing; they're "skipped".
        $skipped += StudentSessionStanding::query()
            ->where('academic_session_id', $source->id)
            ->where('state', 'OPEN')
            ->whereHas('student', function ($q) use ($majorProgramId) {
                $q->whereIn('status', self::EXCLUDED_STATUSES);
                if ($majorProgramId !== null) {
                    $q->whereHas('program', fn ($qq) => $qq->where('major_program_id', $majorProgramId));
                }
            })
            ->count();

        $this->candidates($source, $majorProgramId)
            ->with(['student.program.majorProgram'])
            ->chunkById(self::CHUNK, function ($standings) use ($target, $levels, &$created, &$skipped) {
                $existing = StudentSessionStanding::query()
                    ->where('academic_session_id', $target->id)
                    ->whereIn('student_id', $standings->pluck('student_id'))
                    ->get(['student_id', 'provisional_source_standing_id'])
                    ->keyBy('student_id');

                $rows = [];
                $levelMoves = [];
                foreach ($standings as $standing) {
                    $student = $standing->student;
                    $already = $existing->get($standing->student_id);
                    if ($already !== null) {
                        // Never overwrite. One moved on by an earlier phase-1 run isn't "skipped".
                        if ((int) $already->provisional_source_standing_id !== (int) $standing->id) {
                            $skipped++;
                        }
                        continue;
                    }

                    $levelId = $this->provisionalLevelId($standing, $levels);
                    $rows[] = [
                        'student_id' => $standing->student_id,
                        'academic_session_id' => $target->id,
                        'program_id' => $student->program_id ?? $standing->program_id,
                        'level_id' => $levelId,
                        'registration_status' => $student->status === 'DEFERRED' ? 'DEFERRED' : 'NOT_REGISTERED',
                        'outcome' => 'PENDING',
                        'state' => 'OPEN',
                        'is_provisional' => true,
                        'provisional_source_standing_id' => $standing->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    // A session-only major program has no per-student level (current_level_id stays
                    // null by design), so its students' level is never moved.
                    if (! ($student->program?->majorProgram?->isSessionOnly() ?? false) && (int) $student->current_level_id !== $levelId) {
                        $levelMoves[$levelId][] = $student->id;
                    }
                }

                if ($rows !== []) {
                    StudentSessionStanding::query()->insert($rows);
                    $created += count($rows);
                }
                foreach ($levelMoves as $levelId => $studentIds) {
                    \App\Models\User\Student::query()->whereIn('id', $studentIds)->update(['current_level_id' => $levelId]);
                }
            });

        return [$created, $skipped];
    }

    /**
     * Next level above the SOURCE STANDING's level; the same level at the final
     * level (numeric_value >= duration_years * 100) or when no higher level row
     * exists; the same level for a session-only major program (see README
     * "Deviations": standings.level_id is NOT NULL, so "null level" is stored as
     * the unchanged source level).
     */
    private function provisionalLevelId(StudentSessionStanding $standing, $levels): int
    {
        $current = $levels->firstWhere('id', $standing->level_id);
        $program = $standing->student?->program;
        if ($current === null || ($program?->majorProgram?->isSessionOnly() ?? false)) {
            return (int) $standing->level_id;
        }

        $duration = (int) ($program?->duration_years ?? 0);
        if ($duration > 0 && $current->numeric_value >= $duration * 100) {
            return (int) $standing->level_id;
        }

        $next = $levels->first(fn ($l) => $l->numeric_value > $current->numeric_value);

        return (int) ($next?->id ?? $standing->level_id);
    }

    /** @param ?list<int> $majorProgramIds null = unrestricted (the caller sees every major program). */
    public function list(?array $majorProgramIds): \Illuminate\Support\Collection
    {
        return SessionTransition::query()
            ->when($majorProgramIds !== null, fn ($q) => $q->whereIn('major_program_id', $majorProgramIds))
            ->with(['createdBy', 'sourceSession', 'targetSession'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();
    }
}
