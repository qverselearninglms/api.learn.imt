<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Payment\FeeType;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Modules\Fee\Services\FeeGeneratorService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Session promotion (A47) §7 — on session activation, generate target-session
 * invoices for every student with an OPEN target standing, using their new
 * level. Reuses FeeGeneratorService::createInvoiceIfMissing() for the
 * existing invoice numbering and (user_id, fee_type_id, session_id)
 * uniqueness rule — no second generator.
 *
 * Two-phase progression (2026-11-24): on phase 1 the standings are the
 * provisional ones, so invoices follow the provisional level; the promotion
 * commit reuses feeTypesFor()/applicableTo() to create the final level's
 * invoices for a student whose level it corrected.
 */
class SessionFeeGenerationService
{
    public function __construct(private readonly FeeGeneratorService $generator)
    {
    }

    public function generateForActivatedSession(AcademicSession $session, User $actor): void
    {
        $standings = StudentSessionStanding::query()
            ->where('academic_session_id', $session->id)
            ->where('state', 'OPEN')
            ->with('student')
            ->get();

        if ($standings->isEmpty()) {
            return;
        }

        $feeTypes = $this->feeTypesFor($session);

        foreach ($standings as $standing) {
            $student = $standing->student;
            if ($student === null) {
                continue;
            }

            foreach ($this->applicableTo($feeTypes, $standing->program_id, $standing->level_id) as $feeType) {
                try {
                    $this->generator->createInvoiceIfMissing($student->user_id, $feeType->id, $session->id, $actor->id);
                } catch (Throwable $e) {
                    Log::warning('Session-activation fee generation failed for one student/fee type', [
                        'studentId' => $student->id, 'feeTypeId' => $feeType->id, 'sessionId' => $session->id, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    /** @return Collection<int, FeeType> active fee types that bill students in this session. */
    public function feeTypesFor(AcademicSession $session): Collection
    {
        return FeeType::query()
            ->where('is_active', true)
            ->where(function ($q) use ($session) {
                $q->whereNull('session_id')->orWhere('session_id', $session->id);
            })
            ->where(function ($q) use ($session) {
                $q->whereNull('major_program_id')->orWhere('major_program_id', $session->major_program_id);
            })
            ->get();
    }

    /**
     * @param Collection<int, FeeType> $feeTypes
     * @return Collection<int, FeeType>
     */
    public function applicableTo(Collection $feeTypes, ?int $programId, ?int $levelId): Collection
    {
        return $feeTypes->filter(fn (FeeType $ft) => ($ft->program_id === null || $ft->program_id === $programId)
            && ($ft->level_id === null || $ft->level_id === $levelId))->values();
    }
}
