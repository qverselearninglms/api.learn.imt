<?php

namespace App\Modules\Progression\Jobs;

use App\Models\Academic\Level;
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\PromotionRun;
use App\Models\Progression\PromotionRunItem;
use App\Models\User\Student;
use App\Modules\Progression\Services\PromotionDataGatherer;
use App\Modules\Progression\Services\PromotionEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Session promotion (A47) §6 — computes the preview for every student in a
 * run's major program, chunked (~500) with eager loading, no N+1. Upserts
 * run items; refresh() (keepOverrides) leaves an already-overridden item's
 * final_outcome/override fields untouched.
 */
class PreviewPromotionRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const CHUNK = 500;

    public function __construct(private readonly int $runId, private readonly bool $keepOverrides = false)
    {
    }

    public function handle(PromotionDataGatherer $gatherer, PromotionEngine $engine): void
    {
        /** @var ?PromotionRun $run */
        $run = PromotionRun::query()->find($this->runId);
        // Two-phase progression (2026-11-24): a stale/duplicate dispatch must never re-preview a run
        // that has moved on — on a committed run it would null every item's source_standing_id
        // (the source standings are FINALIZED by then) and break its reverse.
        if ($run === null || ! in_array($run->status, ['QUEUED', 'PREVIEWING'], true)) {
            return;
        }

        $run->update(['status' => 'PREVIEWING']);

        try {
            $policy = PromotionPolicy::forMajorProgram($run->major_program_id);
            $sourceSession = $run->sourceSession;

            $studentIds = Student::query()
                ->whereHas('program', fn ($q) => $q->where('major_program_id', $run->major_program_id))
                ->whereNotIn('status', ['WITHDRAWN', 'GRADUATED'])
                ->pluck('id');

            $total = $studentIds->count();
            $run->update(['total' => $total, 'processed' => 0]);

            $processed = 0;
            $counts = [];
            $exceptionCount = 0;

            foreach ($studentIds->chunk(self::CHUNK) as $chunk) {
                $students = Student::query()->with(['program', 'currentLevel'])->whereIn('id', $chunk)->get();

                DB::transaction(function () use ($students, $run, $policy, $sourceSession, $gatherer, $engine, &$counts, &$exceptionCount) {
                    foreach ($students as $student) {
                        $input = $gatherer->gather($student, $sourceSession, $policy);
                        $result = $engine->decide($input);

                        $standing = \App\Models\Progression\StudentSessionStanding::query()
                            ->where('student_id', $student->id)
                            ->where('academic_session_id', $sourceSession->id)
                            ->where('state', 'OPEN')
                            ->first();

                        // Two-phase progression (2026-11-24) — students.current_level_id is the
                        // PROVISIONAL level once phase 1 has run; the level being decided on is
                        // the one the student held in the source session.
                        $currentLevelId = $standing?->level_id ?? $student->current_level_id;
                        $proposedNextLevelId = match ($result->levelStrategy) {
                            'NEXT' => $input->nextLevelId,
                            'SAME' => $currentLevelId,
                            default => null,
                        };

                        $existing = PromotionRunItem::query()
                            ->where('promotion_run_id', $run->id)
                            ->where('student_id', $student->id)
                            ->first();

                        $snapshot = [
                            'promotion_run_id' => $run->id,
                            'student_id' => $student->id,
                            'source_standing_id' => $standing?->id,
                            'program_id' => $student->program_id,
                            'current_level_id' => $currentLevelId,
                            'proposed_next_level_id' => $proposedNextLevelId,
                            'system_outcome' => $result->outcome,
                            'gpa' => $input->gpa,
                            'cgpa' => $input->cgpa,
                            'credit_units_earned' => $input->creditUnitsEarned,
                            'outstanding_carryover_units' => $input->outstandingCarryoverUnits,
                            'financial_status' => $input->financialStatus,
                            'outstanding_amount' => $input->outstandingAmount,
                            'exception_codes' => $result->exceptionCodes,
                        ];

                        $keepOverride = $existing !== null && $existing->isOverridden();
                        if (! $keepOverride) {
                            $snapshot['final_outcome'] = $result->outcome;
                            $snapshot['final_next_level_id'] = $proposedNextLevelId;
                        }

                        if ($existing !== null) {
                            $existing->update($snapshot);
                        } else {
                            $snapshot['final_outcome'] = $result->outcome;
                            $snapshot['final_next_level_id'] = $proposedNextLevelId;
                            PromotionRunItem::query()->create($snapshot);
                        }

                        $counts[$result->outcome] = ($counts[$result->outcome] ?? 0) + 1;
                        $exceptionCount += count($result->exceptionCodes);
                    }
                });

                $processed += $students->count();
                $run->update(['processed' => $processed, 'counts' => $counts, 'exception_count' => $exceptionCount]);
            }

            $overrideCount = $run->items()->whereNotNull('overridden_by')->count();
            $run->update(['status' => 'PREVIEW_READY', 'override_count' => $overrideCount]);
        } catch (Throwable $e) {
            Log::error('Promotion run preview failed', ['runId' => $this->runId, 'error' => $e->getMessage()]);
            $run->update(['status' => 'FAILED', 'error' => $e->getMessage()]);
        }
    }
}
