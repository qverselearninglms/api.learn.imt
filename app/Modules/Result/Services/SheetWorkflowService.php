<?php

namespace App\Modules\Result\Services;

use App\Models\Course\CourseOffering;
use App\Models\Result\Grade;
use App\Models\Result\GradeAdjustmentBatch;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Enums\RowFlag;
use App\Modules\Result\Exceptions\ResultException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Contract C2.5 / C7 sheet transitions: DRAFT -> SUBMITTED -> APPROVED ->
 * PUBLISHED (publish lives in PublishService). Each transition locks the sheet
 * and its grade rows and updates them in one transaction; every one writes an
 * audit row. Separation of duties: the submitter cannot approve.
 */
class SheetWorkflowService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return Builder<Grade> */
    public function gradesQuery(CourseOffering $offering): Builder
    {
        return Grade::query()->where('course_id', $offering->course_id)->where('semester_id', $offering->semester_id);
    }

    public function submit(CourseOffering $offering, User $actor): ResultSheet
    {
        return $this->transition($offering, $actor, 'DRAFT', function (ResultSheet $sheet, Builder $grades) use ($offering, $actor) {
            $rows = $grades->get();
            if ($rows->isEmpty()) {
                throw ResultException::make('NO_ROWS', 'This sheet has no rows to submit. Pull grades from Moodle first.');
            }
            if ($rows->contains(fn (Grade $g) => $g->hasFlag(RowFlag::SCHEME_UNRESOLVED->value))) {
                throw ResultException::make('SCHEME_UNRESOLVED', 'One or more rows have no resolved grading scheme.');
            }
            if ($rows->contains(fn (Grade $g) => $g->hasFlag(RowFlag::WEIGHTS_UNRESOLVED->value))) {
                throw ResultException::make('WEIGHTS_UNRESOLVED', 'CA/exam weights are set neither in the Moodle gradebook nor on the grading scheme.');
            }
            if ($sheet->unmapped_item_count > 0) {
                throw ResultException::make('UNMAPPED_ITEMS', 'Some Moodle grade items are not mapped to CA or EXAM.');
            }
            if (GradeAdjustmentBatch::query()->where('course_offering_id', $offering->id)->where('status', 'PENDING_APPROVAL')->exists()) {
                throw ResultException::make('PENDING_ADJUSTMENTS', 'Adjustment batches are still waiting for approval.');
            }

            $grades->update(['status' => 'SUBMITTED', 'submitted_by' => $actor->id, 'submitted_at' => now()]);
            $sheet->update(['status' => 'SUBMITTED', 'submitted_by' => $actor->id, 'submitted_at' => now(), 'remarks' => null]);

            return ['DRAFT', 'SUBMITTED', null];
        }, 'UPDATE');
    }

    public function approve(CourseOffering $offering, User $actor, ?string $remarks): ResultSheet
    {
        return $this->transition($offering, $actor, 'SUBMITTED', function (ResultSheet $sheet, Builder $grades) use ($actor, $remarks) {
            if ($sheet->submitted_by !== null && $sheet->submitted_by === $actor->id) {
                throw ResultException::make('SEPARATION_OF_DUTIES', 'The user who submitted a sheet cannot approve it.', 403);
            }

            $grades->update(['status' => 'APPROVED', 'approved_by' => $actor->id, 'approved_at' => now(), 'remarks' => $remarks]);
            $sheet->update(['status' => 'APPROVED', 'approved_by' => $actor->id, 'approved_at' => now(), 'remarks' => $remarks]);

            return ['SUBMITTED', 'APPROVED', $remarks];
        }, 'APPROVE');
    }

    public function reject(CourseOffering $offering, User $actor, string $remarks): ResultSheet
    {
        return $this->transition($offering, $actor, 'SUBMITTED', function (ResultSheet $sheet, Builder $grades) use ($remarks) {
            $grades->update(['status' => 'DRAFT', 'submitted_by' => null, 'submitted_at' => null, 'remarks' => $remarks]);
            $sheet->update(['status' => 'DRAFT', 'submitted_by' => null, 'submitted_at' => null, 'remarks' => $remarks]);

            return ['SUBMITTED', 'DRAFT', $remarks];
        }, 'REJECT');
    }

    public function reopen(CourseOffering $offering, User $actor, string $reason): ResultSheet
    {
        return $this->transition($offering, $actor, 'APPROVED', function (ResultSheet $sheet, Builder $grades) use ($reason) {
            $grades->update(['status' => 'DRAFT', 'approved_by' => null, 'approved_at' => null, 'submitted_by' => null, 'submitted_at' => null, 'remarks' => $reason]);
            $sheet->update(['status' => 'DRAFT', 'approved_by' => null, 'approved_at' => null, 'submitted_by' => null, 'submitted_at' => null, 'remarks' => $reason]);

            return ['APPROVED', 'DRAFT', $reason];
        }, 'UPDATE');
    }

    /**
     * @param callable(ResultSheet, Builder<Grade>): array{0: string, 1: string, 2: string|null} $apply
     */
    private function transition(CourseOffering $offering, User $actor, string $requiredStatus, callable $apply, string $auditAction): ResultSheet
    {
        return DB::transaction(function () use ($offering, $actor, $requiredStatus, $apply, $auditAction) {
            ResultSheet::forOffering($offering->id);
            $sheet = ResultSheet::query()->where('course_offering_id', $offering->id)->lockForUpdate()->firstOrFail();

            // B24.1 — locking a semester/session must actually freeze grades: submit,
            // approve, reject and reopen all went through this one gate, so this single
            // check closes it for every sheet action at once.
            $offering->loadMissing('semester');
            if ($offering->semester?->isLocked()) {
                throw ResultException::make('SEMESTER_LOCKED', 'This semester is locked; result actions are frozen.', 423);
            }

            if ($sheet->status !== $requiredStatus) {
                throw ResultException::make('INVALID_SHEET_STATE', "This result sheet is {$sheet->status}; it must be {$requiredStatus} for this action.");
            }

            $grades = $this->gradesQuery($offering);
            (clone $grades)->lockForUpdate()->get(['id']);

            [$from, $to, $note] = $apply($sheet, $grades);

            $this->audit->log(['userId' => $actor->id, 'action' => $auditAction, 'entityType' => 'ResultSheet', 'entityId' => $sheet->id,
                'oldValues' => ['status' => $from], 'newValues' => ['status' => $to, 'note' => $note, 'courseOfferingId' => $offering->id]]);

            return $sheet->fresh();
        });
    }
}
