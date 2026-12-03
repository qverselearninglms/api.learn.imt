<?php

namespace App\Modules\Result\Controllers;

use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustment;
use App\Models\Result\GradeAdjustmentBatch;
use App\Models\User;
use App\Modules\Result\Requests\AdjustmentBatchRequest;
use App\Modules\Result\Requests\AdjustmentDecisionRequest;
use App\Modules\Result\Requests\AdjustmentRejectRequest;
use App\Modules\Result\Requests\AdjustmentRevertRequest;
use App\Modules\Result\Requests\SingleAdjustmentRequest;
use App\Modules\Result\Services\AdjustmentService;
use App\Modules\Result\Services\ResultScope;
use App\Modules\Result\Services\ResultSheetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Contract C7 "Adjustments (normalization)". */
class AdjustmentController extends ResultBaseController
{
    public function __construct(
        private readonly AdjustmentService $adjustments,
        private readonly ResultScope $scope,
        private readonly ResultSheetService $sheets,
    ) {
    }

    public function preview(AdjustmentBatchRequest $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        return response()->json(['data' => $this->adjustments->preview($offering, $user, $request->validated())]);
    }

    public function store(AdjustmentBatchRequest $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        return response()->json(['data' => $this->serializeBatch($this->adjustments->create($offering, $user, $request->validated()))], Response::HTTP_CREATED);
    }

    /** Batch + single-row history for one offering (never for a tutor). */
    public function history(Request $request, int $offeringId): JsonResponse
    {
        $user = $this->need($request, 'results.view');
        abort_if($this->scope->isTutorOnly($user), Response::HTTP_FORBIDDEN, 'You are not allowed to view adjustments.');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        $batches = GradeAdjustmentBatch::query()->with(['creator', 'approver'])->withCount('adjustments')->where('course_offering_id', $offering->id)->orderByDesc('id')->get();
        $singles = GradeAdjustment::query()->with('grade.student')->whereNull('batch_id')
            ->whereHas('grade', fn ($g) => $g->where('course_id', $offering->course_id)->where('semester_id', $offering->semester_id))->orderByDesc('id')->get();
        $names = User::query()->whereIn('id', $singles->pluck('created_by'))->get()->keyBy('id');

        return response()->json(['data' => [
            'batches' => $batches->map(fn ($b) => $this->serializeBatch($b))->all(),
            'singles' => $singles->map(fn (GradeAdjustment $a) => [
                'id' => $a->id, 'gradeId' => $a->grade_id, 'matricNumber' => $a->grade?->student?->matric_number, 'component' => $a->component,
                'mode' => $a->mode(), 'value' => (float) $a->value, 'appliedDelta' => (float) $a->applied_delta, 'capped' => (bool) $a->capped,
                'reason' => $a->reason, 'status' => $a->status, 'createdBy' => $this->name($names->get($a->created_by)), 'createdAt' => $a->created_at?->toISOString(),
            ])->all(),
        ]]);
    }

    /** Approvals queue. */
    public function queue(Request $request): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust.approve');

        $query = GradeAdjustmentBatch::query()->with(['creator', 'approver'])->withCount('adjustments')
            ->whereIn('course_offering_id', $this->scope->offerings($user)->select('course_offerings.id'))
            ->where('status', $request->query('status', 'PENDING_APPROVAL'))
            ->when($request->filled('semesterId'), fn ($q) => $q->whereHas('offering', fn ($o) => $o->where('semester_id', $request->integer('semesterId'))));

        $page = $query->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json(['data' => collect($page->items())->map(fn ($b) => $this->serializeBatch($b))->all(), 'meta' => $this->meta($page)]);
    }

    public function approve(AdjustmentDecisionRequest $request, int $batchId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust.approve');

        return response()->json(['data' => $this->serializeBatch($this->adjustments->approve($this->batch($user, $batchId), $user, $request->validated('note')))]);
    }

    public function reject(AdjustmentRejectRequest $request, int $batchId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust.approve');

        return response()->json(['data' => $this->serializeBatch($this->adjustments->reject($this->batch($user, $batchId), $user, $request->validated('note')))]);
    }

    public function revert(AdjustmentRevertRequest $request, int $batchId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust');

        return response()->json(['data' => $this->serializeBatch($this->adjustments->revert($this->batch($user, $batchId), $user, $request->validated('reason')))]);
    }

    /** PATCH /results/grades/:id/adjust */
    public function adjustGrade(SingleAdjustmentRequest $request, int $gradeId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.adjust');
        $grade = Grade::query()->find($gradeId);
        abort_if($grade === null, Response::HTTP_NOT_FOUND, 'Grade not found.');
        $offering = $this->scope->offeringForGrade($user, $grade);

        $p = $request->validated();
        $this->adjustments->applySingle($grade, $user, $p['component'], $p['mode'], (float) $p['value'], $p['reason']);

        $row = collect($this->sheets->sheet($offering, $user, false)['rows'])->firstWhere('gradeId', $grade->id);

        return response()->json(['data' => $row]);
    }

    private function batch(User $user, int $batchId): GradeAdjustmentBatch
    {
        $batch = GradeAdjustmentBatch::query()->find($batchId);
        abort_if($batch === null, Response::HTTP_NOT_FOUND, 'Adjustment batch not found.');
        $this->scope->offeringOrFail($user, $batch->course_offering_id);

        return $batch;
    }

    private function name(?User $u): ?string
    {
        return $u === null ? null : trim($u->first_name.' '.$u->last_name);
    }

    private function serializeBatch(GradeAdjustmentBatch $b): array
    {
        $b->loadMissing(['creator', 'approver']);
        $rows = $b->relationLoaded('adjustments') ? $b->adjustments : $b->adjustments()->get();

        return [
            'id' => $b->id, 'offeringId' => $b->course_offering_id, 'type' => $b->type, 'component' => $b->component, 'value' => (float) $b->value,
            'target' => $b->target, 'targetParams' => $b->target_params, 'reason' => $b->reason, 'status' => $b->status,
            'affected' => $b->adjustments_count ?? $rows->count(), 'capped' => $rows->where('capped', true)->count(),
            'createdBy' => $this->name($b->creator), 'createdById' => $b->created_by, 'creatorRole' => $b->creator_role, 'approvedBy' => $this->name($b->approver),
            'approvedAt' => $b->approved_at?->toISOString(), 'decisionNote' => $b->decision_note, 'createdAt' => $b->created_at?->toISOString(),
        ];
    }
}
