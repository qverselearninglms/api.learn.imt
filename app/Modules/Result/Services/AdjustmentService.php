<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustment;
use App\Models\Result\GradeAdjustmentBatch;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Enums\RowFlag;
use Illuminate\Support\Facades\DB;
use App\Modules\Result\Exceptions\ResultException;

/**
 * Contract C2.3/C2.4/C7 normalization. Adjustments never touch raw_* — they
 * are audited records folded on top by GradeComputer, revertable while the
 * sheet is DRAFT. Preview is pure (no writes).
 */
class AdjustmentService
{
    public function __construct(
        private readonly ScoreCalculator $calc,
        private readonly GradeComputer $computer,
        private readonly SchemeResolver $schemes,
        private readonly WeightResolver $weightResolver,
        private readonly ResultScope $scope,
        private readonly AuditService $audit,
    ) {
    }

    /** Domain error carrying the contract's `{ message, code }` body. */
    public static function conflict(string $code, string $message, int $status = 409): ResultException
    {
        return ResultException::make($code, $message, $status);
    }

    /**
     * Pure plan for a batch body: which rows change and how. No writes.
     *
     * @param array{type: string, component: string, value: float|int|string, target: string, targetParams?: array|null} $p
     * @return array{rows: list<array<string, mixed>>, affected: int, capped: int, skipped: int, requiresApproval: bool, before: array, after: array, maxDelta: float}
     */
    public function plan(CourseOffering $offering, User $actor, array $p): array
    {
        $this->assertBatchRules($actor, $p);

        $grades = $this->gradesOf($offering);
        $policy = ResultPolicy::forMajorProgram($offering->academicSession?->major_program_id);
        $comp = $p['component'];
        $mode = $p['type'] === 'SET_MISSING' ? 'SET' : 'ADD';
        $params = $p['targetParams'] ?? [];

        $rows = [];
        $skipped = 0;
        $beforeStats = $afterStats = [];

        foreach ($grades as $grade) {
            $scheme = $grade->grading_scheme_id !== null ? GradingScheme::query()->find($grade->grading_scheme_id) : null;
            $weights = $scheme !== null ? $this->weightResolver->forGrade($grade, $scheme) : null;
            $current = $grade->{$comp === 'CA' ? 'ca_score' : 'exam_score'};
            $current = $current !== null ? (float) $current : null;
            $beforeStats[] = $this->statRow($scheme, $grade->total_score !== null ? (float) $grade->total_score : null);

            $selected = match ($p['target']) {
                'ALL' => true,
                'BELOW_TOTAL' => $grade->total_score !== null && (float) $grade->total_score < (float) ($params['belowTotal'] ?? 0),
                'SELECTED' => in_array($grade->student_id, array_map('intval', $params['studentIds'] ?? []), true),
                'MISSING_ONLY' => $current === null,
                default => false,
            };

            $applicable = $selected && $scheme !== null && $weights !== null
                && ($mode === 'SET' ? $current === null : $current !== null);

            if (! $applicable) {
                $afterStats[] = $this->statRow($scheme, $grade->total_score !== null ? (float) $grade->total_score : null);
                if ($selected) {
                    $skipped++;
                }
                continue;
            }

            $step = $this->calc->applyStep($current, $mode, (float) $p['value'], $weights[strtolower($comp)]);
            $applied = $grade->adjustments()->where('status', 'APPLIED')->orderBy('id')->get()
                ->map(fn (GradeAdjustment $a) => ['component' => $a->component, 'mode' => $a->mode(), 'value' => (float) $a->value])->all();
            $applied[] = ['component' => $comp, 'mode' => $mode, 'value' => (float) $p['value']];
            $after = $this->computer->compute($grade->raw_ca_score !== null ? (float) $grade->raw_ca_score : null, $grade->raw_exam_score !== null ? (float) $grade->raw_exam_score : null, $applied, $scheme, $policy, $weights);
            $afterStats[] = $this->statRow($scheme, $after['total'] ?? null, $after['scale'] ?? null);

            $rows[] = [
                'grade' => $grade, 'before' => $current, 'after' => $step['after'], 'delta' => $step['delta'], 'capped' => $step['capped'],
                'totalBefore' => $grade->total_score !== null ? (float) $grade->total_score : null, 'totalAfter' => $after['total'] ?? null,
            ];
        }

        $maxDelta = collect($rows)->map(fn ($r) => abs($r['delta']))->max() ?? 0.0;
        $threshold = $policy->adjustment_approval_threshold;

        return [
            'rows' => $rows,
            'affected' => count($rows),
            'capped' => collect($rows)->where('capped', true)->count(),
            'skipped' => $skipped,
            'requiresApproval' => ! $this->scope->isAdminLevel($actor) && $threshold !== null && $maxDelta > (float) $threshold,
            'before' => $this->summarise($beforeStats),
            'after' => $this->summarise($afterStats),
            'maxDelta' => $maxDelta,
        ];
    }

    /** POST .../adjustments/preview payload (C8 AdjustmentPreview). */
    public function preview(CourseOffering $offering, User $actor, array $p): array
    {
        $plan = $this->plan($offering, $actor, $p);

        return [
            'affected' => $plan['affected'], 'capped' => $plan['capped'], 'skipped' => $plan['skipped'],
            'requiresApproval' => $plan['requiresApproval'], 'before' => $plan['before'], 'after' => $plan['after'],
            'rows' => collect($plan['rows'])->map(fn ($r) => [
                'gradeId' => $r['grade']->id, 'matricNumber' => $r['grade']->student?->matric_number,
                'before' => $r['totalBefore'], 'after' => $r['totalAfter'], 'capped' => $r['capped'],
            ])->all(),
        ];
    }

    public function create(CourseOffering $offering, User $actor, array $p): GradeAdjustmentBatch
    {
        return DB::transaction(function () use ($offering, $actor, $p) {
            $this->lockDraftSheet($offering);
            $plan = $this->plan($offering, $actor, $p);
            if ($plan['affected'] === 0) {
                throw self::conflict('NO_ROWS_AFFECTED', 'No rows match this adjustment.', 422);
            }

            $status = $plan['requiresApproval'] ? 'PENDING_APPROVAL' : 'APPLIED';
            $mode = $p['type'] === 'SET_MISSING' ? 'SET' : 'ADD';

            $batch = GradeAdjustmentBatch::query()->create([
                'course_offering_id' => $offering->id, 'type' => $p['type'], 'component' => $p['component'], 'value' => $p['value'],
                'target' => $p['target'], 'target_params' => $p['targetParams'] ?? null, 'reason' => $p['reason'],
                'status' => $status, 'created_by' => $actor->id, 'creator_role' => $this->scope->primaryRole($actor),
            ]);

            foreach ($plan['rows'] as $r) {
                GradeAdjustment::query()->create([
                    'grade_id' => $r['grade']->id, 'batch_id' => $batch->id, 'type' => $p['type'], 'component' => $p['component'],
                    'value' => $p['value'], 'applied_delta' => $r['delta'], 'before_value' => $r['before'], 'after_value' => $r['after'],
                    'capped' => $r['capped'], 'reason' => $p['reason'], 'status' => $status, 'created_by' => $actor->id,
                ]);
                if ($status === 'APPLIED') {
                    $this->computer->persist($r['grade']->fresh());
                }
            }

            $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'GradeAdjustmentBatch', 'entityId' => $batch->id,
                'newValues' => ['status' => $status, 'type' => $p['type'], 'component' => $p['component'], 'value' => $p['value'], 'target' => $p['target'], 'affected' => $plan['affected'], 'capped' => $plan['capped'], 'reason' => $p['reason']]]);

            return $batch;
        });
    }

    public function approve(GradeAdjustmentBatch $batch, User $actor, ?string $note): GradeAdjustmentBatch
    {
        return DB::transaction(function () use ($batch, $actor, $note) {
            $batch = GradeAdjustmentBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'PENDING_APPROVAL') {
                throw self::conflict('BATCH_NOT_PENDING', 'This adjustment batch is not awaiting approval.');
            }
            if ($batch->created_by === $actor->id) {
                throw self::conflict('SEPARATION_OF_DUTIES', 'You cannot approve an adjustment batch you created.', 403);
            }
            $this->lockDraftSheet($batch->offering);

            $batch->adjustments()->where('status', 'PENDING_APPROVAL')->update(['status' => 'APPLIED']);
            $batch->update(['status' => 'APPLIED', 'approved_by' => $actor->id, 'approved_at' => now(), 'decision_note' => $note]);
            $batch->adjustments()->with('grade')->get()->each(fn (GradeAdjustment $a) => $this->computer->persist($a->grade->fresh()));

            $this->audit->log(['userId' => $actor->id, 'action' => 'APPROVE', 'entityType' => 'GradeAdjustmentBatch', 'entityId' => $batch->id, 'oldValues' => ['status' => 'PENDING_APPROVAL'], 'newValues' => ['status' => 'APPLIED', 'note' => $note]]);

            return $batch->fresh();
        });
    }

    public function reject(GradeAdjustmentBatch $batch, User $actor, string $note): GradeAdjustmentBatch
    {
        return DB::transaction(function () use ($batch, $actor, $note) {
            $batch = GradeAdjustmentBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== 'PENDING_APPROVAL') {
                throw self::conflict('BATCH_NOT_PENDING', 'This adjustment batch is not awaiting approval.');
            }

            $batch->adjustments()->update(['status' => 'REJECTED']);
            $batch->update(['status' => 'REJECTED', 'approved_by' => $actor->id, 'approved_at' => now(), 'decision_note' => $note]);
            $this->audit->log(['userId' => $actor->id, 'action' => 'REJECT', 'entityType' => 'GradeAdjustmentBatch', 'entityId' => $batch->id, 'oldValues' => ['status' => 'PENDING_APPROVAL'], 'newValues' => ['status' => 'REJECTED', 'note' => $note]]);

            return $batch->fresh();
        });
    }

    public function revert(GradeAdjustmentBatch $batch, User $actor, string $reason): GradeAdjustmentBatch
    {
        return DB::transaction(function () use ($batch, $actor, $reason) {
            $batch = GradeAdjustmentBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->lockDraftSheet($batch->offering);
            if ($batch->status !== 'APPLIED') {
                throw self::conflict('BATCH_NOT_APPLIED', 'Only an applied adjustment batch can be reverted.');
            }

            $batch->adjustments()->where('status', 'APPLIED')->update(['status' => 'REVERTED']);
            $batch->update(['status' => 'REVERTED', 'decision_note' => $reason]);
            $batch->adjustments()->with('grade')->get()->each(fn (GradeAdjustment $a) => $this->computer->persist($a->grade->fresh()));

            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'GradeAdjustmentBatch', 'entityId' => $batch->id, 'oldValues' => ['status' => 'APPLIED'], 'newValues' => ['status' => 'REVERTED', 'reason' => $reason]]);

            return $batch->fresh();
        });
    }

    /**
     * Single-row adjustment (PATCH /results/grades/:id/adjust). Above the
     * major program's threshold a HOD/DEAN cannot self-apply (a lone row has
     * no batch to hold for approval) — they must use a batch.
     *
     * @param 'ADD'|'SET' $mode
     * @param bool $published true only for the SUPER_ADMIN amend-published path
     */
    public function applySingle(Grade $grade, User $actor, string $component, string $mode, float $value, string $reason, bool $published = false): GradeAdjustment
    {
        return DB::transaction(function () use ($grade, $actor, $component, $mode, $value, $reason, $published) {
            $grade = Grade::query()->whereKey($grade->id)->lockForUpdate()->firstOrFail();
            $offering = CourseOffering::query()->where('course_id', $grade->course_id)->where('semester_id', $grade->semester_id)->firstOrFail();

            if ($published) {
                if ($grade->status !== 'PUBLISHED') {
                    throw self::conflict('GRADE_NOT_PUBLISHED', 'Only a published grade can be amended.');
                }
            } else {
                $this->lockDraftSheet($offering);
            }

            $scheme = $grade->grading_scheme_id !== null ? GradingScheme::query()->find($grade->grading_scheme_id) : null;
            $weights = $scheme !== null ? $this->weightResolver->forGrade($grade, $scheme) : null;
            if ($weights === null) {
                throw self::conflict('SCHEME_UNRESOLVED', 'This row has no resolved grading scheme or CA/exam weights.');
            }

            $col = $component === 'CA' ? 'ca_score' : 'exam_score';
            $current = $grade->{$col} !== null ? (float) $grade->{$col} : null;

            if ($mode === 'ADD' && $value < 0 && ! $this->scope->isAdminLevel($actor)) {
                throw self::conflict('NEGATIVE_ADJUSTMENT_FORBIDDEN', 'Only an admin can subtract marks.', 403);
            }
            if ($mode === 'SET' && $current !== null) {
                throw self::conflict('COMPONENT_NOT_MISSING', 'SET is only allowed on a missing component.', 422);
            }
            if ($mode === 'ADD' && $current === null) {
                throw self::conflict('COMPONENT_MISSING', 'This component has no score to add marks to; use SET.', 422);
            }

            $step = $this->calc->applyStep($current, $mode, $value, $weights[strtolower($component)]);
            $policy = ResultPolicy::forMajorProgram($offering->academicSession?->major_program_id);
            $threshold = $policy->adjustment_approval_threshold;
            if (! $published && ! $this->scope->isAdminLevel($actor) && $threshold !== null && abs($step['delta']) > (float) $threshold) {
                throw self::conflict('ABOVE_APPROVAL_THRESHOLD', 'This change exceeds the approval threshold; submit it as an adjustment batch.', 403);
            }

            $adj = GradeAdjustment::query()->create([
                'grade_id' => $grade->id, 'batch_id' => null, 'type' => $mode, 'component' => $component, 'value' => $value,
                'applied_delta' => $step['delta'], 'before_value' => $current, 'after_value' => $step['after'], 'capped' => $step['capped'],
                'reason' => $reason, 'status' => 'APPLIED', 'created_by' => $actor->id,
            ]);

            $old = $grade->only(['ca_score', 'exam_score', 'total_score', 'grade_point']);
            $this->computer->persist($grade->fresh());
            $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'Grade', 'entityId' => $grade->id,
                'oldValues' => $old, 'newValues' => ['adjustment' => ['component' => $component, 'mode' => $mode, 'value' => $value, 'capped' => $step['capped'], 'reason' => $reason, 'amendPublished' => $published]] + $grade->fresh()->only(['ca_score', 'exam_score', 'total_score', 'grade_point'])]);

            return $adj;
        });
    }

    /** Sheet must exist and be DRAFT (row-locked), else 409. */
    private function lockDraftSheet(CourseOffering $offering): ResultSheet
    {
        // B24.1 — adjustments must freeze the same way sheet transitions and publish do.
        $offering->loadMissing('semester');
        if ($offering->semester?->isLocked()) {
            throw self::conflict('SEMESTER_LOCKED', 'This semester is locked; result actions are frozen.', 423);
        }

        ResultSheet::forOffering($offering->id);
        $sheet = ResultSheet::query()->where('course_offering_id', $offering->id)->lockForUpdate()->first();
        if ($sheet->status !== 'DRAFT') {
            throw self::conflict('SHEET_NOT_DRAFT', 'This result sheet is not in DRAFT; reopen or reject it first.');
        }

        return $sheet;
    }

    /** @param array<string, mixed> $p */
    private function assertBatchRules(User $actor, array $p): void
    {
        if ($p['type'] === 'ADD_MARKS' && (float) $p['value'] < 0 && ! $this->scope->isAdminLevel($actor)) {
            throw self::conflict('NEGATIVE_ADJUSTMENT_FORBIDDEN', 'Only an admin can subtract marks.', 403);
        }
        if ($p['type'] === 'SET_MISSING' && (float) $p['value'] < 0) {
            throw self::conflict('INVALID_VALUE', 'SET_MISSING needs a value of 0 or more.', 422);
        }
    }

    /** @return \Illuminate\Support\Collection<int, Grade> */
    private function gradesOf(CourseOffering $offering)
    {
        return Grade::query()->with('student')->where('course_id', $offering->course_id)->where('semester_id', $offering->semester_id)
            ->where('source', 'MOODLE')->orderBy('id')->get();
    }

    /** @return array{total: float|null, pass: bool, grade: string|null} */
    private function statRow(?GradingScheme $scheme, ?float $total, $scale = null): array
    {
        $scale ??= ($scheme !== null ? $this->schemes->lookup($scheme, $total) : null);

        return ['total' => $total, 'pass' => $scheme !== null && $this->schemes->isPass($scheme, $scale, $total), 'grade' => $scale?->grade];
    }

    /** @param list<array{total: float|null, pass: bool, grade: string|null}> $stats */
    private function summarise(array $stats): array
    {
        $scored = collect($stats)->whereNotNull('total');
        $dist = collect($stats)->whereNotNull('grade')->groupBy('grade')->map(fn ($g, $k) => ['grade' => $k, 'count' => $g->count()])->values()->all();

        return [
            'average' => $scored->isEmpty() ? 0.0 : $this->calc->round2((float) $scored->avg('total')),
            'passRate' => $scored->isEmpty() ? 0.0 : $this->calc->round2($scored->where('pass', true)->count() / $scored->count() * 100),
            'distribution' => $dist,
        ];
    }
}
