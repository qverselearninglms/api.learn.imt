<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\Result\Grade;
use App\Models\Result\ResultPolicy;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Jobs\NotifyResultsPublishedJob;
use App\Modules\Result\Jobs\RecomputeAggregatesJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contract C7 publishing: preview, scoped publish with the (per-major-program)
 * fee gate, withheld pick-up on the next publish, SUPER_ADMIN amend. Publish
 * runs in one transaction with row locks so a double click / double request
 * can never publish a row twice; CGPA/term-summary recompute and
 * notifications are queued after commit.
 */
class PublishService
{
    public function __construct(
        private readonly ResultScope $scope,
        private readonly FeeGate $feeGate,
        private readonly AuditService $audit,
        private readonly AdjustmentService $adjustments,
    ) {
    }

    /**
     * APPROVED grades in scope for a semester, each tagged withheld or not.
     *
     * @param array{majorProgramId?: int|null, programId?: int|null, courseOfferingIds?: list<int>|null} $filters
     * @return Collection<int, array{grade: Grade, offeringId: int, sessionId: int, majorProgramId: int|null, withheld: bool}>
     */
    private function candidates(User $actor, int $semesterId, array $filters, bool $lock): Collection
    {
        $offerings = $this->scope->offerings($actor, $filters['majorProgramId'] ?? null)
            ->with('academicSession')->where('semester_id', $semesterId)
            ->when(! empty($filters['courseOfferingIds']), fn ($q) => $q->whereIn('id', $filters['courseOfferingIds']))
            ->get()->keyBy('course_id');

        if ($offerings->isEmpty()) {
            return collect();
        }

        // B24.3 — defense in depth: a row with no total score (e.g. Kes Emeka, SOC 102 —
        // approved with nothing entered) must never be publishable even if it somehow got
        // approved; the real gate is SheetWorkflowService::approve()'s own check below.
        $query = Grade::query()->where('semester_id', $semesterId)->where('status', 'APPROVED')->whereNotNull('total_score')->whereIn('course_id', $offerings->keys())
            ->when(! empty($filters['programId']), fn ($q) => $q->whereHas('student', fn ($s) => $s->where('program_id', $filters['programId'])));
        if ($lock) {
            $query->lockForUpdate();
        }
        $grades = $query->get();

        $rows = $grades->map(function (Grade $g) use ($offerings) {
            /** @var CourseOffering $o */
            $o = $offerings[$g->course_id];

            return ['grade' => $g, 'offeringId' => $o->id, 'sessionId' => $o->academic_session_id, 'majorProgramId' => $o->academicSession?->major_program_id, 'withheld' => false];
        });

        $policies = [];
        $debtors = [];
        return $rows->map(function (array $r) use (&$policies, &$debtors, $rows) {
            $policies[$r['majorProgramId']] ??= ResultPolicy::forMajorProgram($r['majorProgramId']);
            if ($policies[$r['majorProgramId']]->fee_gate_enabled) {
                $debtors[$r['sessionId']] ??= $this->feeGate->indebtedStudents($r['sessionId'], $rows->where('sessionId', $r['sessionId'])->pluck('grade.student_id'));
                $r['withheld'] = isset($debtors[$r['sessionId']][$r['grade']->student_id]);
            }

            return $r;
        })->values();
    }

    /** GET /results/publish/preview (C8 PublishPreview). */
    public function preview(User $actor, int $semesterId, ?int $majorProgramId): array
    {
        $rows = $this->candidates($actor, $semesterId, ['majorProgramId' => $majorProgramId], false);
        $students = Student::query()->with('program')->whereIn('id', $rows->pluck('grade.student_id')->unique())->get()->keyBy('id');

        $programs = $rows->groupBy(fn ($r) => $students[$r['grade']->student_id]->program_id)->map(function ($group, $programId) use ($students) {
            $first = $students[$group->first()['grade']->student_id]->program;

            return [
                'programId' => (int) $programId, 'programName' => $first?->name ?? 'Unknown', 'approved' => $group->count(),
                'wouldPublish' => $group->where('withheld', false)->count(), 'wouldWithhold' => $group->where('withheld', true)->count(),
            ];
        })->values()->all();

        $offeringIds = $this->scope->offerings($actor, $majorProgramId)->where('semester_id', $semesterId)->pluck('id');
        $notApproved = ResultSheet::query()->whereIn('course_offering_id', $offeringIds)->whereIn('status', ['DRAFT', 'SUBMITTED'])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('grades')->join('course_offerings as co', function ($j) {
                $j->on('co.course_id', '=', 'grades.course_id')->on('co.semester_id', '=', 'grades.semester_id');
            })->whereColumn('co.id', 'result_sheets.course_offering_id'))->count();

        // Reports the gate for every major program in scope (or the requested one), not just those
        // that happen to have approved rows right now — so it agrees with GET /results/policies/{id}.
        $programIds = $majorProgramId !== null
            ? [$majorProgramId]
            : $this->scope->offerings($actor)->where('semester_id', $semesterId)->with('academicSession')->get()->map(fn ($o) => $o->academicSession?->major_program_id)->filter()->unique()->all();
        $gateOn = collect($programIds)->contains(fn ($id) => ResultPolicy::forMajorProgram($id)->fee_gate_enabled);

        return ['semesterId' => $semesterId, 'programs' => $programs, 'sheetsNotApproved' => $notApproved, 'feeGateEnabled' => $gateOn];
    }

    /**
     * @param array{majorProgramId?: int|null, programId?: int|null, courseOfferingIds?: list<int>|null} $filters
     * @return array{semesterId: int, published: int, withheld: int, sheetsAffected: int}
     */
    public function publish(User $actor, int $semesterId, array $filters = []): array
    {
        // B24.1 — a locked semester must not be publishable, even if its sheets were
        // already APPROVED before the lock (the whole submit→approve→publish pipeline
        // is frozen the moment a semester locks, not just the earlier steps).
        $semester = \App\Models\Academic\Semester::query()->find($semesterId);
        if ($semester?->isLocked()) {
            throw new \App\Modules\Result\Exceptions\ResultException('SEMESTER_LOCKED', 'This semester is locked; results cannot be published.', 423);
        }

        $result = DB::transaction(function () use ($actor, $semesterId, $filters) {
            $rows = $this->candidates($actor, $semesterId, $filters, true);
            $publish = $rows->where('withheld', false);
            $withheld = $rows->where('withheld', true);

            if ($publish->isNotEmpty()) {
                Grade::query()->whereIn('id', $publish->pluck('grade.id'))->where('status', 'APPROVED')
                    ->update(['status' => 'PUBLISHED', 'published_by' => $actor->id, 'published_at' => now()]);
            }

            $sheetsAffected = 0;
            foreach ($publish->pluck('offeringId')->unique() as $offeringId) {
                $sheet = ResultSheet::forOffering($offeringId)->syncStatusFromGrades();
                if ($sheet->status === 'PUBLISHED' && $sheet->published_at === null) {
                    $sheet->update(['published_at' => now()]);
                }
                $sheetsAffected++;
            }

            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Grade', 'entityId' => $semesterId,
                'oldValues' => ['status' => 'APPROVED'], 'newValues' => ['status' => 'PUBLISHED', 'count' => $publish->count(), 'withheld' => $withheld->count(), 'filters' => $filters]]);

            return [
                'summary' => ['semesterId' => $semesterId, 'published' => $publish->count(), 'withheld' => $withheld->count(), 'sheetsAffected' => $sheetsAffected],
                'studentIds' => $publish->pluck('grade.student_id')->unique()->values()->all(),
            ];
        });

        if ($result['studentIds'] !== []) {
            $this->defer(new RecomputeAggregatesJob($semesterId, $result['studentIds'], $actor->id));
            $this->defer(new NotifyResultsPublishedJob($semesterId, $result['studentIds'], $actor->id));
        }

        return $result['summary'];
    }

    /**
     * Backend brief item 7 (2026-09-28): a result withheld for outstanding
     * fees stayed withheld forever after the student paid — nothing
     * re-checked the fee gate until someone re-ran publish by hand. Called
     * from PaymentService::onInvoicePaid()/waiveInvoice() so a cleared debt
     * releases the student's own results within that same request/job, not
     * on the next unrelated admin publish. Reuses exactly the same
     * candidates() logic a manual publish already uses (APPROVED,
     * whereNotNull('total_score'), fee-gate re-checked fresh), scoped to
     * this one student — idempotent, since it only ever touches rows still
     * APPROVED. A locked semester is skipped, same as a manual publish.
     *
     * @return array{released: int, semesterIds: list<int>}
     */
    public function releaseForStudent(int $studentId): array
    {
        $semesterIds = Grade::query()->where('student_id', $studentId)->where('status', 'APPROVED')
            ->whereNotNull('total_score')->distinct()->pluck('semester_id');

        $released = 0;
        $touchedSemesters = [];

        foreach ($semesterIds as $semesterId) {
            $semester = \App\Models\Academic\Semester::query()->find($semesterId);
            if ($semester === null || $semester->isLocked()) {
                continue;
            }

            $eligible = DB::transaction(function () use ($semesterId, $studentId) {
                $offerings = CourseOffering::query()->with('academicSession')->where('semester_id', $semesterId)->get()->keyBy('course_id');
                if ($offerings->isEmpty()) {
                    return collect();
                }

                $grades = Grade::query()->where('semester_id', $semesterId)->where('student_id', $studentId)
                    ->where('status', 'APPROVED')->whereNotNull('total_score')->whereIn('course_id', $offerings->keys())
                    ->lockForUpdate()->get();

                $eligible = $grades->filter(function (Grade $g) use ($offerings) {
                    $o = $offerings[$g->course_id] ?? null;
                    if ($o === null) {
                        return false;
                    }
                    $policy = ResultPolicy::forMajorProgram($o->academicSession?->major_program_id);
                    if (! $policy->fee_gate_enabled) {
                        return true;
                    }

                    return ! isset($this->feeGate->indebtedStudents((int) $o->academic_session_id, [$g->student_id])[$g->student_id]);
                });

                if ($eligible->isEmpty()) {
                    return collect();
                }

                Grade::query()->whereIn('id', $eligible->pluck('id'))->where('status', 'APPROVED')
                    ->update(['status' => 'PUBLISHED', 'published_at' => now()]);

                foreach ($eligible->pluck('course_id')->unique() as $courseId) {
                    $sheet = ResultSheet::forOffering($offerings[$courseId]->id)->syncStatusFromGrades();
                    if ($sheet->status === 'PUBLISHED' && $sheet->published_at === null) {
                        $sheet->update(['published_at' => now()]);
                    }
                }

                return $eligible;
            });

            if ($eligible->isNotEmpty()) {
                $released += $eligible->count();
                $touchedSemesters[] = (int) $semesterId;
                \Illuminate\Support\Facades\Log::channel('payments')->info('Withheld result(s) released after fee clearance', [
                    'studentId' => $studentId, 'semesterId' => $semesterId, 'gradeIds' => $eligible->pluck('id')->all(),
                ]);
                $this->defer(new RecomputeAggregatesJob((int) $semesterId, [$studentId], $this->systemActorId()));
            }
        }

        return ['released' => $released, 'semesterIds' => $touchedSemesters];
    }

    private static ?int $systemActorId = null;

    /**
     * A real, valid `users.id` to attribute a system-triggered write to
     * (audit `user_id` and RecomputeAggregatesJob's actor are both real
     * foreign keys, never null) — the oldest super_admin account, cached
     * for the life of the request/job.
     */
    private function systemActorId(): int
    {
        return self::$systemActorId ??= (int) (User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->oldest('id')->value('id') ?? 1);
    }

    /** POST /results/grades/{id}/amend — SUPER_ADMIN only; recomputes CGPA and notifies the student. */
    public function amend(Grade $grade, User $actor, string $component, string $mode, float $value, string $reason): Grade
    {
        $this->adjustments->applySingle($grade, $actor, $component, $mode, $value, $reason, true);

        $this->defer(new RecomputeAggregatesJob($grade->semester_id, [$grade->student_id], $actor->id));
        $this->defer(new NotifyResultsPublishedJob($grade->semester_id, [$grade->student_id], $actor->id, true));

        return $grade->fresh();
    }

    /**
     * Runs a post-commit job off the request path: with the `sync` queue driver
     * (production today) that means after the response is sent; with a real
     * driver it is a normal queued job with retries.
     */
    private function defer(object $job): void
    {
        config('queue.default') === 'sync' ? dispatch($job)->afterResponse() : dispatch($job);
    }
}
