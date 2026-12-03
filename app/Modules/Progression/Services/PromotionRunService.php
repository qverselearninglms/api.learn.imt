<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Level;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\PromotionRun;
use App\Models\Progression\PromotionRunItem;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Progression\Jobs\CommitPromotionRunJob;
use App\Modules\Progression\Jobs\PreviewPromotionRunJob;
use App\Modules\Progression\Exceptions\ProgressionException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session promotion (A47) §6 — promotion run lifecycle. The preview and
 * commit computations themselves live in their Job classes so they can be
 * chunked and dispatched after the response (QUEUE_CONNECTION=sync).
 */
class PromotionRunService
{
    public function __construct(
        private readonly ReadinessService $readiness,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * B30 item 12 / B25 item 9 — $targetSessionId is null only for a
     * SESSION-structured major program's genuinely final, one-off session
     * (PromotionRunController::store() already enforces this is the only
     * case it's allowed to be omitted).
     *
     * Two-phase progression (2026-11-24): the B26 missing_grades: "CARRYOVER"
     * option is gone; GRADES_MISSING always blocks (the controller refuses the
     * field with MISSING_GRADES_NOT_ALLOWED).
     */
    public function create(int $majorProgramId, int $sourceSessionId, ?int $targetSessionId, User $actor): PromotionRun
    {
        $source = AcademicSession::query()->findOrFail($sourceSessionId);
        $target = $targetSessionId !== null ? AcademicSession::query()->find($targetSessionId) : null;

        $check = $this->readiness->sessionClose($source, $target);
        if (! $check['ready']) {
            throw ProgressionException::make('READINESS_FAILED', 'This session is not ready to be closed.', ['readiness' => $check]);
        }

        $run = PromotionRun::query()->create([
            'major_program_id' => $majorProgramId,
            'source_session_id' => $sourceSessionId,
            'target_session_id' => $targetSessionId,
            'status' => 'QUEUED',
            'created_by' => $actor->id,
        ]);

        dispatch(new PreviewPromotionRunJob($run->id))->afterResponse();

        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => $run->only(['major_program_id', 'source_session_id', 'target_session_id'])]);

        return $run;
    }

    public function refresh(PromotionRun $run, User $actor): PromotionRun
    {
        $this->assertEditable($run);
        $run->update(['status' => 'PREVIEWING']);
        dispatch(new PreviewPromotionRunJob($run->id, keepOverrides: true))->afterResponse();
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => ['action' => 'refresh']]);

        return $run->fresh();
    }

    public function overrideOne(PromotionRun $run, int $itemId, string $finalOutcome, string $reason, User $actor): PromotionRunItem
    {
        $this->assertEditable($run);

        /** @var PromotionRunItem $item */
        $item = $run->items()->findOrFail($itemId);
        $this->applyOverride($item, $finalOutcome, $reason, $actor);

        return $item->fresh();
    }

    /** @param list<int> $itemIds */
    public function bulkOverride(PromotionRun $run, array $itemIds, string $finalOutcome, string $reason, User $actor): int
    {
        $this->assertEditable($run);

        $items = $run->items()->whereIn('id', $itemIds)->get();
        foreach ($items as $item) {
            $this->applyOverride($item, $finalOutcome, $reason, $actor);
        }

        return $items->count();
    }

    private function applyOverride(PromotionRunItem $item, string $finalOutcome, string $reason, User $actor): void
    {
        if (trim($reason) === '') {
            throw ProgressionException::make('OVERRIDE_REASON_REQUIRED', 'An override reason is required.');
        }

        $strategy = $finalOutcome === $item->system_outcome ? null : $this->levelStrategyFor($finalOutcome);
        $finalNextLevelId = match ($strategy) {
            'NONE' => null,
            'SAME' => $item->current_level_id,
            'NEXT' => $this->nextLevelId($item->current_level_id),
            default => $item->final_next_level_id,
        };

        $old = $item->only(['final_outcome', 'final_next_level_id', 'override_reason']);
        $item->update([
            'final_outcome' => $finalOutcome,
            'final_next_level_id' => $finalNextLevelId,
            'override_reason' => $reason,
            'overridden_by' => $actor->id,
            'overridden_at' => now(),
        ]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PromotionRunItem', 'entityId' => $item->id, 'oldValues' => $old, 'newValues' => $item->only(['final_outcome', 'final_next_level_id', 'override_reason'])]);
    }

    public function commit(PromotionRun $run, string $confirmTargetSessionName, User $actor): PromotionRun
    {
        abort_unless($run->status === 'PREVIEW_READY', Response::HTTP_CONFLICT, 'RUN_NOT_EDITABLE: this run is not ready to commit.');

        // B30 item 12 follow-up (found live 2026-10-03) — a real crash my
        // own earlier fix introduced: target_session_id became nullable
        // (a SESSION-structured major program's genuinely final run), but
        // this still unconditionally dereferenced $run->targetSession->
        // name, a null-pointer error the moment that relation is null.
        // There's no "destination" to confirm for a no-target run, so the
        // confirmation instead names the SOURCE session being closed —
        // confirming "yes, I am closing this out for good, no promotion
        // target" is the real semantic equivalent of "confirm the
        // destination" when there genuinely isn't one.
        $targetName = $run->targetSession?->name ?? $run->sourceSession?->name;
        if ($targetName === null || $confirmTargetSessionName !== $targetName) {
            throw ProgressionException::make('CONFIRMATION_MISMATCH', 'The confirmation text does not match the ' . ($run->targetSession === null ? 'source' : 'target') . ' session name.');
        }

        $run->update(['status' => 'COMMITTING']);
        dispatch(new CommitPromotionRunJob($run->id, $actor->id))->afterResponse();

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => ['action' => 'commit']]);

        return $run->fresh();
    }

    public function reverse(PromotionRun $run, string $reason, User $actor): PromotionRun
    {
        abort_unless($run->isReversible(), Response::HTTP_CONFLICT, 'RUN_NOT_REVERSIBLE: this run can no longer be reversed.');
        if (trim($reason) === '') {
            throw ProgressionException::make('OVERRIDE_REASON_REQUIRED', 'A reason is required to reverse a run.');
        }

        // Two-phase progression (2026-11-24) — a reverse puts every student back
        // where phase 1 left them (README "Reverse"): source standings OPEN/PENDING,
        // target standings provisional again, everything the commit dropped,
        // cancelled, created or locked undone from what it recorded on the run/items.
        $restoredEnrollmentIds = [];

        \DB::transaction(function () use ($run, $reason, $actor, &$restoredEnrollmentIds) {
            $run->items()->orderBy('id')->chunkById(500, function ($items) use ($run, &$restoredEnrollmentIds) {
                foreach ($items as $item) {
                    $this->reverseItem($run, $item, $restoredEnrollmentIds);
                }
            });

            if (! empty($run->locked_semester_ids)) {
                \App\Models\Academic\Semester::query()->whereIn('id', $run->locked_semester_ids)->update(['locked_at' => null, 'locked_by' => null]);
            }
            if ($run->locked_session) {
                AcademicSession::query()->whereKey($run->source_session_id)->update(['locked_at' => null, 'locked_by' => null]);
            }

            $run->update(['status' => 'REVERSED', 'reversed_by' => $actor->id, 'reversed_at' => now(), 'reverse_reason' => $reason]);
        });

        // Re-enrolled courses go back to Moodle too (outside the transaction: a Moodle failure must not undo the reverse).
        $moodle = app(\App\Modules\MoodleSync\Services\MoodleSyncService::class);
        foreach (\App\Models\Enrollment\StudentEnrollment::query()->whereIn('id', $restoredEnrollmentIds)->get() as $enrollment) {
            try {
                $moodle->pushEnrollment($enrollment->id, $actor);
                $moodle->syncCohortMembership($enrollment, add: true);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Moodle sync failed restoring an enrollment on promotion reverse', ['runId' => $run->id, 'enrollmentId' => $enrollment->id, 'error' => $e->getMessage()]);
            }
        }

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => [
            'status' => 'REVERSED', 'reason' => $reason,
            'unlocked_semester_ids' => $run->locked_semester_ids ?? [], 'unlocked_session' => (bool) $run->locked_session,
            'restored_enrollment_count' => count($restoredEnrollmentIds),
        ]]);

        return $run->fresh();
    }

    /** @param list<int> $restoredEnrollmentIds collects the enrollments set back to ENROLLED, for the Moodle push */
    private function reverseItem(PromotionRun $run, PromotionRunItem $item, array &$restoredEnrollmentIds): void
    {
        $sourceStanding = $item->source_standing_id !== null ? StudentSessionStanding::query()->find($item->source_standing_id) : null;
        $sourceStanding?->update([
            'state' => 'OPEN', 'outcome' => 'PENDING', 'system_outcome' => null,
            'next_level_id' => null, 'decided_by' => null, 'decided_at' => null,
            'promotion_run_id' => null,
        ]);

        $target = $run->target_session_id !== null
            ? StudentSessionStanding::query()->where('student_id', $item->student_id)->where('academic_session_id', $run->target_session_id)->first()
            : null;

        if ($item->provisional_level_id !== null) {
            // Phase 1 had put this student on a provisional standing: back to exactly that.
            $target?->update(['level_id' => $item->provisional_level_id, 'is_provisional' => true, 'state' => 'OPEN', 'promotion_run_id' => null]);
            $restoreLevelId = $item->provisional_level_id;
        } else {
            // No provisional standing (a run committed before two-phase progression, or a target
            // opened without phase 1): the target standing was created by this run, so it's voided
            // and its unpaid invoices cancelled, as before.
            if ($target !== null && (int) $target->promotion_run_id === (int) $run->id) {
                $target->update(['state' => 'VOIDED']);
                \App\Models\Payment\Invoice::query()
                    ->where('session_id', $run->target_session_id)
                    ->where('student_id', $item->student_id)
                    ->where('amount_paid', 0)
                    ->update(['status' => 'CANCELLED']);
            }
            $restoreLevelId = $sourceStanding?->level_id;
        }

        if ($restoreLevelId !== null) {
            \App\Models\User\Student::query()->whereKey($item->student_id)->where(fn ($q) => $q->whereNull('current_level_id')->orWhere('current_level_id', '!=', $restoreLevelId))
                ->update(['current_level_id' => $restoreLevelId]);
        }

        if (! empty($item->dropped_enrollment_ids)) {
            $ids = \App\Models\Enrollment\StudentEnrollment::query()->whereIn('id', $item->dropped_enrollment_ids)->whereIn('status', ['DROPPED', 'WITHDRAWN'])->pluck('id')->all();
            \App\Models\Enrollment\StudentEnrollment::query()->whereIn('id', $ids)->update(['status' => 'ENROLLED', 'dropped_at' => null]);
            array_push($restoredEnrollmentIds, ...$ids);
        }
        if (! empty($item->cancelled_invoice_ids)) {
            \App\Models\Payment\Invoice::query()->whereIn('id', $item->cancelled_invoice_ids)->where('status', 'CANCELLED')->update(['status' => 'PENDING']);
        }
        if (! empty($item->created_invoice_ids)) {
            \App\Models\Payment\Invoice::query()->whereIn('id', $item->created_invoice_ids)->where('amount_paid', 0)->where('status', '!=', 'CANCELLED')->update(['status' => 'CANCELLED']);
        }
    }

    public function discard(PromotionRun $run, User $actor): void
    {
        abort_unless(in_array($run->status, ['QUEUED', 'PREVIEWING', 'PREVIEW_READY', 'FAILED'], true), Response::HTTP_CONFLICT, 'RUN_NOT_EDITABLE: this run cannot be discarded.');

        $run->update(['status' => 'DISCARDED']);
        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => ['status' => 'DISCARDED']]);
    }

    private function assertEditable(PromotionRun $run): void
    {
        abort_unless($run->status === 'PREVIEW_READY', Response::HTTP_CONFLICT, 'RUN_NOT_EDITABLE: this run is not editable.');
    }

    private function levelStrategyFor(string $outcome): string
    {
        return match ($outcome) {
            'PROMOTED', 'PROMOTED_WITH_CARRYOVER', 'PROMOTED_ON_PROBATION' => 'NEXT',
            'GRADUATING', 'ADVISED_TO_WITHDRAW', 'NOT_EVALUATED' => 'NONE',
            default => 'SAME',
        };
    }

    private function nextLevelId(int $currentLevelId): ?int
    {
        $current = Level::query()->find($currentLevelId);
        if ($current === null) {
            return null;
        }

        return Level::query()->where('numeric_value', '>', $current->numeric_value)->orderBy('numeric_value')->value('id');
    }
}
