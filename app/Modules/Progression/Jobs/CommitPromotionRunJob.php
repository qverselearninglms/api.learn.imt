<?php

namespace App\Modules\Progression\Jobs;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\Invoice;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\PromotionRun;
use App\Models\Progression\PromotionRunItem;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Enrollment\Services\EnrollmentService;
use App\Modules\Fee\Services\FeeGeneratorService;
use App\Modules\Progression\Services\CarryoverService;
use App\Modules\Progression\Services\ReadinessService;
use App\Modules\Progression\Services\SessionFeeGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Session promotion (A47) §6 — applies a run's outcomes. Chunked, one
 * transaction per chunk, restart-safe: only items with committed_at still
 * null are processed, and the target standing is upserted by its unique
 * (student_id, academic_session_id) key so a re-run after a crash can't
 * double-apply.
 *
 * Two-phase progression (2026-11-24, README "Phase 2b"): the commit now
 * (1) re-checks readiness, (2) locks the source session and its semesters
 * itself, and (3) RECONCILES the provisional target standings phase 1 created
 * instead of creating them: a student whose final level differs from the
 * provisional one is "level adjusted" (wrong-level enrollments dropped, the
 * provisional level's unpaid level-specific invoices cancelled, the final
 * level's invoices created), and a GRADUATING / ADVISED_TO_WITHDRAW student's
 * provisional standing is voided. Everything touched is recorded on the item
 * so PromotionRunService::reverse() can undo exactly that.
 */
class CommitPromotionRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const CHUNK = 500;
    private const NO_TARGET_OUTCOMES = ['GRADUATING', 'ADVISED_TO_WITHDRAW'];

    /** @var ?Collection<int, \App\Models\Payment\FeeType> target-session fee types, resolved once per run */
    private ?Collection $targetFeeTypes = null;

    /** @var ?Collection<int, int> target-session semester ids */
    private ?Collection $targetSemesterIds = null;

    public function __construct(private readonly int $runId, private readonly int $committerId)
    {
    }

    public function handle(): void
    {
        /** @var ?PromotionRun $run */
        $run = PromotionRun::query()->find($this->runId);
        // Only a run PromotionRunService::commit() handed over; a duplicate dispatch is a no-op.
        if ($run === null || $run->status !== 'COMMITTING') {
            return;
        }

        try {
            // 1. Grading may have moved since the preview (it continues after phase 1) — re-check.
            $source = $run->sourceSession;
            $check = app(ReadinessService::class)->sessionClose($source, $run->targetSession, $run->id);
            if (! $check['ready']) {
                $run->update(['status' => 'FAILED', 'error' => json_encode(['code' => 'READINESS_FAILED', 'message' => 'This session is no longer ready to be closed.', 'readiness' => $check])]);

                return;
            }

            // 2. Freeze the source session's results (phase 1 left them open for grading).
            $this->lockSource($run, $source);

            $run->items()->whereNull('committed_at')->orderBy('id')->chunkById(self::CHUNK, function ($items) use ($run) {
                DB::transaction(function () use ($items, $run) {
                    foreach ($items as $item) {
                        $this->commitItem($item, $run);
                    }
                });
            });

            $levelAdjusted = $run->items()->where('level_adjusted', true)->count();
            $run->update(['status' => 'COMMITTED', 'committed_by' => $this->committerId, 'committed_at' => now(), 'level_adjusted_count' => $levelAdjusted]);

            app(AuditService::class)->log(['userId' => $this->committerId, 'action' => 'UPDATE', 'entityType' => 'PromotionRun', 'entityId' => $run->id, 'newValues' => [
                'status' => 'COMMITTED', 'locked_semester_ids' => $run->locked_semester_ids ?? [], 'locked_session' => (bool) $run->locked_session,
                'level_adjusted_count' => $levelAdjusted,
            ]]);
        } catch (Throwable $e) {
            Log::error('Promotion run commit failed', ['runId' => $this->runId, 'error' => $e->getMessage()]);
            $run->update(['status' => 'FAILED', 'error' => $e->getMessage()]);
        }
    }

    private function lockSource(PromotionRun $run, AcademicSession $source): void
    {
        DB::transaction(function () use ($run, $source) {
            $semesterIds = Semester::query()->where('academic_session_id', $source->id)->whereNull('locked_at')->pluck('id')->all();
            if ($semesterIds !== []) {
                Semester::query()->whereIn('id', $semesterIds)->update(['locked_at' => now(), 'locked_by' => $this->committerId]);
            }

            $lockedSession = false;
            if (! $source->isLocked()) {
                $source->update(['locked_at' => now(), 'locked_by' => $this->committerId]);
                $lockedSession = true;
            }

            // A restarted commit keeps what an earlier attempt locked.
            $run->update([
                'locked_semester_ids' => array_values(array_unique(array_merge($run->locked_semester_ids ?? [], $semesterIds))),
                'locked_session' => $run->locked_session || $lockedSession,
            ]);

            if ($semesterIds !== [] || $lockedSession) {
                app(AuditService::class)->log(['userId' => $this->committerId, 'action' => 'UPDATE', 'entityType' => 'AcademicSession', 'entityId' => $source->id, 'newValues' => [
                    'locked_by_promotion_run' => $run->id, 'locked_session' => $lockedSession, 'locked_semester_ids' => $semesterIds,
                ]]);
            }
        });
    }

    private function commitItem(PromotionRunItem $item, PromotionRun $run): void
    {
        $student = Student::query()->with(['program', 'currentLevel'])->find($item->student_id);
        if ($student === null) {
            $item->update(['committed_at' => now()]);

            return;
        }

        // README: a student with no source standing gets no effect at all — their target
        // standing and level (provisional or not) are left exactly as they are.
        if ($item->source_standing_id === null) {
            $item->update(['committed_at' => now()]);

            return;
        }

        $decidedBy = $item->overridden_by ?? $this->committerId;

        StudentSessionStanding::query()->whereKey($item->source_standing_id)->update([
            'system_outcome' => $item->system_outcome,
            'outcome' => $item->final_outcome,
            'next_level_id' => $item->final_next_level_id,
            'gpa' => $item->gpa,
            'cgpa' => $item->cgpa,
            'credit_units_earned' => $item->credit_units_earned,
            'outstanding_carryover_units' => $item->outstanding_carryover_units,
            'financial_status' => $item->financial_status,
            'outstanding_amount' => $item->outstanding_amount,
            'decided_by' => $decidedBy,
            'decided_at' => now(),
            'promotion_run_id' => $run->id,
            'state' => 'FINALIZED',
        ]);

        $skipTarget = in_array($item->final_outcome, self::NO_TARGET_OUTCOMES, true)
            || in_array($student->status, ['WITHDRAWN', 'GRADUATED'], true);

        $provisional = $run->target_session_id !== null
            ? StudentSessionStanding::query()->where('student_id', $item->student_id)->where('academic_session_id', $run->target_session_id)->first()
            : null;
        $isProvisional = $provisional !== null && $provisional->is_provisional && $provisional->state === 'OPEN';

        $record = [
            'provisional_level_id' => $isProvisional ? $provisional->level_id : null,
            'level_adjusted' => false,
            'dropped_enrollment_ids' => [],
            'cancelled_invoice_ids' => [],
            'created_invoice_ids' => [],
            'fee_adjustment_needed' => false,
        ];

        if ($skipTarget) {
            if ($isProvisional) {
                $this->voidProvisional($provisional, $item, $run, $record);
                // They're done with this programme's levels: back to the level they finished at.
                if ($item->current_level_id !== null && $student->current_level_id !== $item->current_level_id) {
                    $student->update(['current_level_id' => $item->current_level_id]);
                }
            }

            $item->update($record + ['committed_at' => now()]);

            return;
        }

        // B30 item 12 (2026-09-29) — target_session_id is nullable now
        // (SESSION-structured major programs, B25 item 9), which only
        // ever makes sense when EVERY student in the run resolves to a
        // no-target outcome. If a run somehow has no target session but
        // this particular student's outcome actually needs one (e.g. a
        // multi-session Foundational-style programme where this student
        // isn't in their final session), fail loudly instead of writing a
        // StudentSessionStanding with a null academic_session_id.
        if ($run->target_session_id === null) {
            throw new \RuntimeException("Promotion run {$run->id}: student {$item->student_id} resolved to outcome '{$item->final_outcome}', which needs a target session, but this run has none. Refusing to commit this item.");
        }

        $level = $item->final_next_level_id ?? $item->current_level_id;

        // The level is set before the reconciliation so carryovers are derived at the FINAL level.
        if ($student->current_level_id !== $level) {
            $student->update(['current_level_id' => $level]);
            $student->load('currentLevel');
        }

        if ($isProvisional && (int) $provisional->level_id !== (int) $level) {
            $record['level_adjusted'] = true;
            $this->adjustLevel($student, $provisional, (int) $level, $item, $run, $record);
        }

        StudentSessionStanding::query()->updateOrCreate(
            ['student_id' => $item->student_id, 'academic_session_id' => $run->target_session_id],
            [
                'program_id' => $item->program_id,
                'level_id' => $level,
                // A provisional standing keeps what the student did during phase 1 (REGISTERED stays REGISTERED).
                'registration_status' => $isProvisional ? $provisional->registration_status : ($student->status === 'DEFERRED' ? 'DEFERRED' : 'NOT_REGISTERED'),
                'outcome' => 'PENDING',
                'state' => 'OPEN',
                'is_provisional' => false,
                'promotion_run_id' => $run->id,
            ]
        );

        $item->update($record + ['committed_at' => now()]);
    }

    /** GRADUATING / ADVISED_TO_WITHDRAW: the provisional next-session place is withdrawn. */
    private function voidProvisional(StudentSessionStanding $provisional, PromotionRunItem $item, PromotionRun $run, array &$record): void
    {
        $provisional->update(['state' => 'VOIDED', 'promotion_run_id' => $run->id]);

        $enrollments = StudentEnrollment::query()
            ->where('student_id', $item->student_id)
            ->whereIn('semester_id', $this->targetSemesterIds($run))
            ->where('status', 'ENROLLED')
            ->with(['offering.semester', 'student.program'])
            ->get();
        $record['dropped_enrollment_ids'] = $this->drop($enrollments, $run);

        $unpaid = Invoice::query()
            ->where('session_id', $run->target_session_id)
            ->where('student_id', $item->student_id)
            ->whereIn('status', ['PENDING', 'OVERDUE'])
            ->where('amount_paid', 0)
            ->pluck('id')->all();
        $record['cancelled_invoice_ids'] = $this->cancel($unpaid, $run, $item);
        $record['fee_adjustment_needed'] = Invoice::query()
            ->where('session_id', $run->target_session_id)
            ->where('student_id', $item->student_id)
            ->where('status', 'PARTIALLY_PAID')
            ->exists();
    }

    /** Final level differs from the provisional one: fix enrollments and level-specific fees. */
    private function adjustLevel(Student $student, StudentSessionStanding $provisional, int $finalLevelId, PromotionRunItem $item, PromotionRun $run, array &$record): void
    {
        // Enrollments: keep the final level's curriculum and outstanding carryovers, drop the rest.
        $keepCourseIds = ProgramCourse::query()
            ->where('program_id', $student->program_id)
            ->whereHas('course', fn ($q) => $q->where('level_id', $finalLevelId))
            ->pluck('course_id');
        $policy = PromotionPolicy::forMajorProgram((int) $run->major_program_id);
        $carryoverCourseIds = app(CarryoverService::class)->outstandingCourses($student, $policy)->pluck('course.id');
        $keep = $keepCourseIds->merge($carryoverCourseIds)->map(fn ($id) => (int) $id)->unique()->all();

        $wrongLevel = StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereIn('semester_id', $this->targetSemesterIds($run))
            ->where('status', 'ENROLLED')
            ->with(['offering.semester', 'student.program'])
            ->get()
            ->reject(fn (StudentEnrollment $e) => in_array((int) $e->offering?->course_id, $keep, true));
        $record['dropped_enrollment_ids'] = $this->drop($wrongLevel, $run);

        // Invoices of fee types specific to the provisional level.
        $provisionalLevelInvoices = Invoice::query()
            ->where('session_id', $run->target_session_id)
            ->where('student_id', $student->id)
            ->where('status', '!=', 'CANCELLED')
            ->whereHas('feeType', fn ($q) => $q->where('level_id', $provisional->level_id))
            ->get();
        $unpaid = $provisionalLevelInvoices->filter(fn (Invoice $i) => (float) $i->amount_paid <= 0 && in_array($i->status, ['PENDING', 'OVERDUE'], true))->pluck('id')->all();
        $record['cancelled_invoice_ids'] = $this->cancel($unpaid, $run, $item);
        // Partly (or fully) paid at the wrong level: left alone for the bursary to settle.
        $record['fee_adjustment_needed'] = $provisionalLevelInvoices->contains(fn (Invoice $i) => (float) $i->amount_paid > 0);

        // The final level's invoices.
        $fees = app(SessionFeeGenerationService::class);
        $applicable = $fees->applicableTo($this->targetFeeTypes($run), $student->program_id, $finalLevelId)
            ->filter(fn ($ft) => $ft->level_id !== null);
        $generator = app(FeeGeneratorService::class);
        foreach ($applicable as $feeType) {
            $invoice = $generator->createInvoiceIfMissing($student->user_id, $feeType->id, $run->target_session_id, $this->committerId);
            if ($invoice->wasRecentlyCreated) {
                $record['created_invoice_ids'][] = $invoice->id;
            } elseif ($invoice->status === 'CANCELLED' && (float) $invoice->amount_paid <= 0) {
                // e.g. cancelled by an earlier, reversed run: re-issued, and owned by this run now.
                $invoice->update(['status' => 'PENDING']);
                $record['created_invoice_ids'][] = $invoice->id;
            }
        }
    }

    /**
     * Drops through EnrollmentService::drop() (which also unenrols in Moodle), as the committer.
     *
     * @param Collection<int, StudentEnrollment> $enrollments
     * @return list<int>
     */
    private function drop(Collection $enrollments, PromotionRun $run): array
    {
        $dropped = [];
        if ($enrollments->isEmpty()) {
            return $dropped;
        }

        $committer = User::query()->findOrFail($this->committerId);
        $service = app(EnrollmentService::class);
        foreach ($enrollments as $enrollment) {
            try {
                $service->drop($enrollment, "Promotion run {$run->id}: course not on the student's final level", $committer);
                $dropped[] = $enrollment->id;
            } catch (\App\Modules\Progression\Exceptions\ProgressionException $e) {
                // CARRYOVER_NOT_DROPPABLE: a carryover stays — exactly what we want.
                Log::info('Promotion commit kept an undroppable enrollment', ['runId' => $run->id, 'enrollmentId' => $enrollment->id, 'code' => $e->errorCode]);
            }
        }

        return $dropped;
    }

    /** @param list<int> $invoiceIds @return list<int> */
    private function cancel(array $invoiceIds, PromotionRun $run, PromotionRunItem $item): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        Invoice::query()->whereIn('id', $invoiceIds)->update(['status' => 'CANCELLED']);
        app(AuditService::class)->log(['userId' => $this->committerId, 'action' => 'UPDATE', 'entityType' => 'Invoice', 'entityId' => $invoiceIds[0], 'newValues' => [
            'status' => 'CANCELLED', 'invoice_ids' => $invoiceIds, 'promotion_run_id' => $run->id, 'student_id' => $item->student_id,
        ]]);

        return array_values($invoiceIds);
    }

    private function targetSemesterIds(PromotionRun $run): Collection
    {
        return $this->targetSemesterIds ??= Semester::query()->where('academic_session_id', $run->target_session_id)->pluck('id');
    }

    private function targetFeeTypes(PromotionRun $run): Collection
    {
        return $this->targetFeeTypes ??= app(SessionFeeGenerationService::class)->feeTypesFor($run->targetSession);
    }
}
