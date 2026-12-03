<?php

namespace App\Modules\Admission\Services;

use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionApplication;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Admission\AdmissionStageProgress;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\Academic\AcademicSession;
use App\Models\Document\ApplicationDocument;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Services\FeeGeneratorService;
use App\Modules\Fee\Services\PaymentService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use App\Modules\User\Services\StudentCreationService;
use App\Modules\Admission\Services\EntryVerificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Dynamic Admission, API_CONTRACTS.md §4 — GET /admission/me/stages and
 * its 4 action endpoints. The backend now owns progress: status for
 * PROGRAM_CHOICE/PAYMENT/FORM/DECISION is derived on every read from the
 * existing program-choice/invoice/application/admission records (never
 * duplicated into a table); only CONTENT/DOCUMENT_UPLOAD need stored
 * state, in admission_stage_progress.
 */
class AdmissionStageProgressService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly FeeGeneratorService $feeGenerator,
        private readonly StudentCreationService $studentCreation,
        private readonly MoodleSyncService $moodleSync,
    ) {
    }

    public function resolve(User $user): array
    {
        $activeSession = app(ApplicantSessionResolver::class)->sessionFor($user->id);
        $application = AdmissionApplication::query()->where('user_id', $user->id)->with('program')->first();
        $admission = Admission::query()->whereHas('application', fn($q) => $q->where('user_id', $user->id))->latest('id')->first();
        $programChoice = AdmissionProgramChoice::currentFor($user->id);

        $programId = $application?->program_id ?? $programChoice?->program_id;
        // A22 — explicit, since resolveEffective() only auto-derives
        // majorProgramId from a non-null programId; before PROGRAM_CHOICE
        // completes, programId is still null here but the applicant may
        // already have a major program chosen via MAJOR_PROGRAM_CHOICE.
        // Deliberately does NOT fall back to $programChoice?->program?->
        // major_program_id — per A23, once resolveEffective() gets a
        // non-null majorProgramId it becomes fully decoupled, no fallback
        // to the institution default at all. Inferring a majorProgramId
        // just from the chosen program (without the applicant ever having
        // gone through an explicit MAJOR_PROGRAM_CHOICE stage) would empty
        // out this applicant's entire PROCESS sequence the moment their
        // major program has no PROCESS steps of its own adopted yet — the
        // default, current-live state for every major program in this
        // deployment (A23's known, flagged gap). Confirmed by reproduction
        // 2026-09-16 before this comment was written: inferring it here
        // dropped a real applicant's 6-step sequence to zero steps.
        $majorProgramId = $application?->program?->major_program_id
            ?? $programChoice?->major_program_id;

        $steps = app(AdmissionStepService::class)->resolveEffective('PROCESS', $programId, $majorProgramId);

        // Never an empty process (2026-11-19, "Admission process isn't
        // configured yet" for a real applicant): the institution default,
        // put back if it is missing, and the super admins are told why.
        if ($steps->isEmpty()) {
            $before = $this->explainSteps($user, $programId, $majorProgramId);
            $steps = app(AdmissionStepService::class)->resolveEffective('PROCESS', $programId, null);
            $restored = 0;
            if ($steps->isEmpty()) {
                $restored = StandardAdmissionProcess::ensureDefault();
                $steps = app(AdmissionStepService::class)->resolveEffective('PROCESS', $programId, null);
            }
            Log::warning('Admission process resolved empty; institution default used', $before + ['restoredDefaultSteps' => $restored, 'nowSteps' => $steps->count()]);
            app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
                'empty-process|' . ($majorProgramId ?? 'none') . '|' . ($programId ?? 'none'),
                'Admission process had no steps for an applicant',
                "{$user->email} had no admission process steps, so the institution default was used" . ($restored > 0 ? " (it was missing and has been restored: $restored steps)" : '') . ".\n"
                    . 'Major program #' . ($majorProgramId ?? '-') . ', programme #' . ($programId ?? '-') . '. '
                    . "Major program steps: {$before['majorProgramSteps']} ({$before['majorProgramActive']} on); institution default: {$before['defaultSteps']} ({$before['defaultActive']} on).\n"
                    . 'Set up the process for this major program under Admissions settings if it should differ.',
                ['super_admin'],
            );
        }

        // Fee-scoping only (never step resolution — see the note above):
        // looser than $majorProgramId, since resolveFeeType() has its own
        // safe institution-wide fallback rather than A23's all-or-nothing
        // decoupling, so inferring from the chosen program here can only
        // ever find a MORE correct fee, never produce an empty result the
        // way reusing it for step resolution would.
        $feeMajorProgramId = $majorProgramId ?? $programChoice?->program?->major_program_id;

        $stages = [];
        $blocked = false;
        $currentStageKey = null;

        foreach ($steps as $step) {
            [$status, $state, $blockedReason] = $blocked
                ? ['BLOCKED', [], null]
                : $this->resolveStage($step, $user, $activeSession, $application, $admission, $programChoice, $feeMajorProgramId);

            if ($status === 'BLOCKED') {
                $blocked = true;
            }
            if ($currentStageKey === null && $status !== 'COMPLETED') {
                $currentStageKey = $step->step_key;
            }

            $stages[] = [
                'id' => $step->id,
                'key' => $step->step_key,
                'type' => $step->stage_type,
                'label' => $step->label,
                'description' => $step->description,
                'icon' => $step->icon,
                'order' => $step->step_order,
                'status' => $status,
                'completedAt' => null,
                'blockedReason' => $blockedReason,
                'config' => $step->config,
                'state' => $state,
            ];
        }

        if ($currentStageKey === null && $stages !== []) {
            $currentStageKey = end($stages)['key'];
        }

        return [
            'sessionId' => $activeSession?->id,
            'programId' => $programId,
            'currentStageKey' => $currentStageKey,
            'stages' => $stages,
            // Direct entry / transfer check (2026-11-28); null for UTME.
            'entryVerification' => EntryVerificationService::statusFor($programChoice),
        ];
    }

    /**
     * Why an applicant gets the steps they get (2026-11-19): every input of
     * the resolution and how many PROCESS steps exist in each scope. Used by
     * the empty-process alert and by `php artisan admission:explain-stages`.
     *
     * @return array<string, mixed>
     */
    public function explainSteps(User $user, ?int $programId = null, ?int $majorProgramId = null): array
    {
        $application = AdmissionApplication::query()->where('user_id', $user->id)->with('program')->first();
        $choice = AdmissionProgramChoice::currentFor($user->id);
        $programId ??= $application?->program_id ?? $choice?->program_id;
        $majorProgramId ??= $application?->program?->major_program_id ?? $choice?->major_program_id;
        $count = fn ($q, $active = null) => (clone $q)->when($active !== null, fn ($x) => $x->where('is_active', $active))->count();
        $major = AdmissionStepDefinition::query()->where('group', 'PROCESS')->where('major_program_id', $majorProgramId)->whereNull('program_id');
        $default = AdmissionStepDefinition::query()->where('group', 'PROCESS')->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id');
        $program = AdmissionStepDefinition::query()->where('group', 'PROCESS')->where('program_id', $programId);

        return [
            'userId' => $user->id,
            'email' => $user->email,
            'applicationId' => $application?->id,
            'applicationStatus' => $application?->status,
            'applicationProgramId' => $application?->program_id,
            'applicationProgramMajorProgramId' => $application?->program?->major_program_id,
            'choiceProgramId' => $choice?->program_id,
            'choiceMajorProgramId' => $choice?->major_program_id,
            'programId' => $programId,
            'majorProgramId' => $majorProgramId,
            'majorProgramSteps' => $majorProgramId !== null ? $count($major) : 0,
            'majorProgramActive' => $majorProgramId !== null ? $count($major, true) : 0,
            'programSteps' => $programId !== null ? $count($program) : 0,
            'defaultSteps' => $count($default),
            'defaultActive' => $count($default, true),
            'resolvedSteps' => app(AdmissionStepService::class)->resolveEffective('PROCESS', $programId, $majorProgramId)->map(fn ($s) => "{$s->step_key} ({$s->stage_type})")->all(),
        ];
    }

    /** @return array{0: string, 1: array, 2: ?string} [status, state, blockedReason] */
    private function resolveStage(AdmissionStepDefinition $step, User $user, ?AcademicSession $session, ?AdmissionApplication $application, ?Admission $admission, ?AdmissionProgramChoice $programChoice, ?int $feeMajorProgramId): array
    {
        return match ($step->stage_type) {
            'MAJOR_PROGRAM_CHOICE' => $this->resolveMajorProgramChoice($programChoice),
            'PROGRAM_CHOICE' => $this->resolveProgramChoice($programChoice),
            'PAYMENT' => $this->resolvePayment($user, $step->config ?? [], $feeMajorProgramId),
            'FORM' => $this->resolveForm($application),
            'DECISION' => $this->resolveDecision($application, $admission),
            'CONTENT' => $this->resolveContent($user, $session, $step),
            'DOCUMENT_UPLOAD' => $this->resolveDocumentUpload($user, $session, $step),
            'COMPLETE' => ['NOT_STARTED', [], null],
            default => ['NOT_STARTED', [], null],
        };
    }

    private function resolveMajorProgramChoice(?AdmissionProgramChoice $choice): array
    {
        if ($choice === null || $choice->major_program_id === null) {
            return ['NOT_STARTED', [], null];
        }

        return ['COMPLETED', [
            'majorProgramId' => $choice->major_program_id,
            'majorProgramName' => $choice->majorProgram?->name,
        ], null];
    }

    private function resolveProgramChoice(?AdmissionProgramChoice $choice): array
    {
        if ($choice === null || $choice->program_id === null) {
            return ['NOT_STARTED', [], null];
        }

        return ['COMPLETED', [
            'programId' => $choice->program_id,
            'programName' => $choice->program?->name,
            'entryMode' => $choice->entry_mode,
            'studyMode' => $choice->study_mode,
        ], null];
    }

    private function resolvePayment(User $user, array $config, ?int $feeMajorProgramId): array
    {
        $feeType = $this->resolveFeeType($config, $feeMajorProgramId);
        if ($feeType === null) {
            return ['NOT_STARTED', ['feeCategory' => $config['feeCategory'] ?? null], null];
        }

        $invoice = self::withCurrentPrice(Invoice::query()->where('user_id', $user->id)->where('fee_type_id', $feeType->id)->latest('id')->first(), $feeType);

        // Once an invoice exists, ITS amount is what initiatePayment() charges
        // (outstanding = invoice amount - paid), so the card shows that — not
        // the fee type's current amount, which an admin may have changed after
        // the invoice was created (2026-10-12: card and gateway must agree).
        $amount = $invoice !== null ? (float) $invoice->amount : (float) $feeType->amount;
        $amountPaid = (float) ($invoice?->amount_paid ?? 0);
        $balance = $amount - $amountPaid;
        $minimumPayable = ! empty($config['allowInstallments']) && isset($config['minimumPercent'])
            ? round($amount * ((float) $config['minimumPercent'] / 100), 2)
            : $amount;

        $state = [
            'feeTypeId' => $feeType->id, 'feeName' => $feeType->name, 'feeCategory' => $feeType->category, 'currency' => 'NGN',
            'amount' => $amount, 'amountPaid' => $amountPaid, 'balance' => max(0, $balance),
            'invoiceId' => $invoice?->id, 'minimumPayable' => $minimumPayable,
        ];

        // Bug fixed 2026-09-22 (A29, live): this used to also mark COMPLETED
        // (and, via resolve()'s "first non-COMPLETED stage" loop, let
        // currentStageKey skip straight past this stage) the moment
        // amountPaid reached minimumPayable — the threshold that unlocks
        // *starting* the invoice's payment, not evidence the fee is
        // actually paid off. A real student (Mary Solomon, Tuition
        // Payment, minimumPayable 90000 of 180000) who paid exactly the
        // minimum installment was shown "🎉 Admission Process Complete!"
        // while genuinely owing ₦90,000. Gated on balance<=0 now, which
        // also correctly treats a WAIVED invoice (balance cleared without
        // invoice->status ever becoming literally 'PAID') as complete —
        // the old $invoice->status === 'PAID' branch wouldn't have.
        $status = match (true) {
            $invoice === null => 'NOT_STARTED',
            $balance <= 0 => 'COMPLETED',
            $amountPaid > 0 => 'IN_PROGRESS',
            default => 'NOT_STARTED',
        };

        return [$status, $state, null];
    }

    // A26 follow-up, confirmed live 2026-09-16: this had no majorProgramId
    // awareness at all for the feeCategory path — Foundational Programmes
    // has no APPLICATION-category FeeType of its own, so a bare ->first()
    // silently handed a Foundational applicant Part-Time Programmes' real
    // Application Fee row (majorProgramId 2) instead of either the right
    // fee or a clean "not configured" error. Fixed to follow the same
    // most-specific-else-institution-wide resolution A12/A22 already
    // established for every other majorProgramId-bearing resource in this
    // codebase — never a cross-major-program match.
    private function resolveFeeType(array $config, ?int $feeMajorProgramId): ?FeeType
    {
        if (! empty($config['feeTypeId'])) {
            return FeeType::query()->find($config['feeTypeId']);
        }
        if (! empty($config['feeCategory'])) {
            $query = FeeType::query()->where('category', $config['feeCategory'])->where('is_active', true);

            if ($feeMajorProgramId !== null) {
                $scoped = (clone $query)->where('major_program_id', $feeMajorProgramId)->first();
                if ($scoped !== null) {
                    return $scoped;
                }
            }

            return $query->whereNull('major_program_id')->first();
        }

        return null;
    }

    private function resolveForm(?AdmissionApplication $application): array
    {
        if ($application === null) {
            return ['NOT_STARTED', [], null];
        }

        if ($application->status === 'denied') {
            // Not a dead end (2026-11-19): the applicant sees why and can correct and resubmit.
            return ['BLOCKED', $this->deniedState($application), 'APPLICATION_REJECTED'];
        }

        return ['COMPLETED', ['applicationId' => $application->id, 'applicationStatus' => $application->status], null];
    }

    /** @return array<string, mixed> */
    private function deniedState(AdmissionApplication $application): array
    {
        return [
            'applicationStatus' => 'denied',
            'applicationId' => $application->id,
            'applicationNumber' => $application->application_number,
            'denialReason' => $application->review_comments,
            'deniedAt' => optional($application->reviewed_at)?->toISOString(),
            'canResubmit' => true,
            'resubmissionCount' => (int) $application->resubmission_count,
        ];
    }

    private function resolveDecision(?AdmissionApplication $application, ?Admission $admission): array
    {
        if ($application !== null && $application->status === 'denied') {
            return ['BLOCKED', $this->deniedState($application), 'APPLICATION_REJECTED'];
        }
        if ($admission === null) {
            return ['NOT_STARTED', [], null];
        }

        if ($admission->status === 'EXPIRED') {
            return ['BLOCKED', ['offerStatus' => 'expired'], 'OFFER_EXPIRED'];
        }
        if ($admission->status === 'DECLINED') {
            return ['BLOCKED', ['offerStatus' => 'declined'], 'OFFER_DECLINED'];
        }

        $state = [
            'applicationStatus' => $application?->status,
            'offerStatus' => strtolower($admission->status),
            'offerExpiryDate' => optional($admission->expiry_date)?->toDateString(),
            'admissionId' => $admission->id,
        ];

        return [$admission->status === 'ACCEPTED' ? 'COMPLETED' : 'IN_PROGRESS', $state, null];
    }

    private function resolveContent(User $user, ?AcademicSession $session, AdmissionStepDefinition $step): array
    {
        $config = $step->config ?? [];
        $progress = $this->findProgress($user, $session, $step);
        $acknowledgedAt = $progress?->data['acknowledgedAt'] ?? null;

        // requireAcknowledgement=false — nothing for the applicant to do,
        // treated as always satisfied (this app tracks acknowledgement,
        // not "viewed").
        $status = empty($config['requireAcknowledgement']) || $acknowledgedAt !== null ? 'COMPLETED' : 'NOT_STARTED';

        return [$status, ['acknowledgedAt' => $acknowledgedAt], null];
    }

    private function resolveDocumentUpload(User $user, ?AcademicSession $session, AdmissionStepDefinition $step): array
    {
        $config = $step->config ?? [];
        $required = collect($config['documents'] ?? []);
        $progress = $this->findProgress($user, $session, $step);
        $uploaded = collect($progress?->data['documents'] ?? [])->keyBy('key');

        $documents = $required->map(fn($doc) => [
            'key' => $doc['key'],
            'documentId' => $uploaded->get($doc['key'])['documentId'] ?? null,
            'fileName' => $uploaded->get($doc['key'])['fileName'] ?? null,
        ])->values()->all();

        $allRequiredPresent = $required->every(fn($doc) => empty($doc['required']) || $uploaded->has($doc['key']));

        return [$allRequiredPresent ? 'COMPLETED' : ($uploaded->isEmpty() ? 'NOT_STARTED' : 'IN_PROGRESS'), ['documents' => $documents], null];
    }

    private function findProgress(User $user, ?AcademicSession $session, AdmissionStepDefinition $step): ?AdmissionStageProgress
    {
        if ($session === null) {
            return null;
        }

        return AdmissionStageProgress::query()
            ->where('user_id', $user->id)->where('session_id', $session->id)->where('stage_key', $step->step_key)
            ->first();
    }

    /**
     * §4.4 (dynamic-admission/API_CONTRACTS.md, added 2026-09-19 — fixes
     * A31): the applicant->student promotion used to fire only from
     * PaymentService, keyed on an invoice's FeeType being literally named
     * "Tuition Fee" — which structurally could never fire for a major
     * program whose resolved PROCESS sequence has no stage matching that
     * exact name, and, more fundamentally, assumed every sequence has a
     * DECISION stage before its terminal payment (false for Certificate
     * Programmes: CHOICE_PROGRAM -> ACCESS_FEE -> TUITION_PAYMENT ->
     * COMPLETE, no FORM/DECISION at all). A real Certificate applicant
     * (Adaeze Eze) who fully paid was stuck as "Applicant" forever as a
     * result — confirmed live, already fixed for existing affected users
     * via a manual admin backfill (see UserModuleService::
     * promoteApplicantToStudent()) before this general fix existed.
     *
     * Driven entirely by this applicant's own resolved sequence (the same
     * resolve() above computes for GET /admission/me/stages) instead of
     * any fixed assumption about which stages exist. Two independent
     * triggers, both funnelling into the same idempotent promotion:
     *
     * (a) The sequence has genuinely reached its COMPLETE stage — every
     *     real stage before it COMPLETED. This is the general §4.4 case,
     *     and already correctly handles "does a DECISION stage exist" on
     *     its own: resolveDecision() only ever returns COMPLETED once the
     *     offer is ACCEPTED, so if a DECISION stage is present in this
     *     applicant's sequence, currentStageKey structurally cannot reach
     *     COMPLETE without it — no separate check needed here.
     * (b) The LAST substantive stage in the sequence (whatever it is) is
     *     a PAYMENT stage that has received any payment at all, even
     *     partial — generalizes the pre-existing, deliberate 2026-09-01
     *     product decision ("even if it is in installments, his/her
     *     status should be changed completely") beyond a literal "Tuition
     *     Fee" name match to whichever stage is actually last in THIS
     *     applicant's own resolved sequence. Deliberately independent of
     *     (a) and of resolvePayment()'s own status field — a partially-
     *     paid applicant is meant to be a real Student with dashboard
     *     access (this trigger) while still correctly SEEING that stage
     *     as not-yet-COMPLETED with a balance owing (A29's fix, above) —
     *     not a contradiction, two different questions about one event.
     *
     * Call after any action that could change either signal: an invoice
     * payment (any fee, not just ones named "Tuition Fee"), a CONTENT
     * acknowledgement, a DOCUMENT_UPLOAD, an offer accept. Idempotent and
     * safe to call unconditionally every time — a no-op once the user is
     * already a Student, and a no-op if neither trigger condition holds.
     */
    public function maybeCompleteAdmission(User $user): void
    {
        if (Student::query()->where('user_id', $user->id)->exists()) {
            return;
        }

        $resolved = $this->resolve($user);
        $stages = collect($resolved['stages']);
        $completeStage = $stages->firstWhere('type', 'COMPLETE');
        if ($completeStage === null) {
            return;
        }

        $reachedComplete = $resolved['currentStageKey'] === $completeStage['key'];

        $lastSubstantive = $stages->reject(fn(array $s) => $s['type'] === 'COMPLETE')->last();
        $partialPaymentOnTerminalStage = $lastSubstantive !== null
            && $lastSubstantive['type'] === 'PAYMENT'
            && (float) ($lastSubstantive['state']['amountPaid'] ?? 0) > 0;

        if (! $reachedComplete && ! $partialPaymentOnTerminalStage) {
            return;
        }

        try {
            $student = $this->studentCreation->createStudentForUser($user->id);
            Log::info('Student record auto-created from resolved admission sequence', [
                'userId' => $user->id,
                'studentId' => $student->id,
                'trigger' => $reachedComplete ? 'sequence-reached-complete' : 'partial-payment-on-terminal-stage',
            ]);
        } catch (Throwable $e) {
            Log::warning('Student auto-creation failed from resolved admission sequence', ['userId' => $user->id, 'error' => $e->getMessage()]);

            return;
        }

        // Mirrors onAcceptanceFeePaid()'s own "treat the real-world event
        // as authoritative" reasoning below — an applicant whose sequence
        // is genuinely complete (or who's paid enough of the terminal fee
        // to be promoted early per (b) above) is, by definition, admitted,
        // whether or not a formal Admission row's status was ever
        // separately flipped. A Certificate applicant has no Admission
        // row at all (nothing to update); a Part-Time/Foundational one's
        // should already be ACCEPTED by the time this fires, so this is
        // ordinarily a no-op there too — purely defensive.
        $admission = Admission::query()->whereHas('application', fn($q) => $q->where('user_id', $user->id))->latest('id')->first();
        if ($admission !== null && $admission->status !== 'ACCEPTED') {
            $admission->update(['status' => 'ACCEPTED']);
        }

        try {
            $this->moodleSync->onTuitionVerified($user->id);
        } catch (Throwable $e) {
            Log::warning('Moodle sync failed after auto-creating student', ['userId' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /**
     * Same computation `resolve()`'s $feeMajorProgramId does inline —
     * extracted so `initiatePayment()` (which doesn't otherwise need the
     * full resolved stage list) can get just this. Deliberately looser
     * than `resolve()`'s own $majorProgramId (used for step resolution) —
     * falls back to the chosen program's own major_program_id, not just
     * the program choice row's explicit column (only ever set via a real
     * MAJOR_PROGRAM_CHOICE stage, which most deployments don't have yet).
     * Safe here specifically because resolveFeeType() has its own
     * institution-wide fallback rather than A23's all-or-nothing step
     * decoupling — see resolve()'s own comment for why this same
     * inference would be dangerous if reused for step resolution instead.
     */
    private function resolveFeeMajorProgramId(User $user): ?int
    {
        $application = AdmissionApplication::query()->where('user_id', $user->id)->with('program')->first();
        if ($application?->program?->major_program_id !== null) {
            return $application->program->major_program_id;
        }

        $programChoice = AdmissionProgramChoice::currentFor($user->id);

        return $programChoice?->major_program_id ?? $programChoice?->program?->major_program_id;
    }

    /**
     * A fee must be paid before the step that follows it (2026-10-29):
     * every PAYMENT stage ahead of the applicant's first $stageType stage, in
     * their OWN resolved sequence, must be fully paid. This is the exact fee
     * the stepper and payment card use (any name, any amount, per major
     * program). The old check only knew an invoice literally named
     * "Application Fee" and quoted a fixed ₦10,000, so an applicant who paid
     * their program's own application fee was told to pay first.
     *
     * Returns false when the sequence has no $stageType stage, so the caller
     * can fall back to its own legacy check.
     */
    public function assertFeesPaidBefore(User $user, string $stageType): bool
    {
        $stages = $this->resolve($user)['stages'];
        $targetIndex = collect($stages)->search(fn (array $stage) => $stage['type'] === $stageType);
        if ($targetIndex === false) {
            return false;
        }

        foreach (array_slice($stages, 0, $targetIndex) as $stage) {
            if ($stage['type'] !== 'PAYMENT' || $stage['status'] === 'COMPLETED') {
                continue;
            }
            $state = $stage['state'] ?? [];
            $due = (float) ($state['balance'] ?? $state['amount'] ?? 0);
            $fee = $state['feeName'] ?? $stage['label'];

            abort(Response::HTTP_FORBIDDEN, "FEE_NOT_PAID: {$fee} not paid" . ($due > 0 ? '. Please pay ₦' . number_format($due, 2) . ' first.' : '. Please complete that payment first.'));
        }

        return true;
    }

    private function findStageOrFail(User $user, string $key): AdmissionStepDefinition
    {
        $resolved = $this->resolve($user);
        $stageRow = collect($resolved['stages'])->firstWhere('key', $key);
        abort_if($stageRow === null, Response::HTTP_NOT_FOUND, 'STAGE_NOT_FOUND');

        $step = AdmissionStepDefinition::query()->find($stageRow['id']);

        return $step;
    }

    private function requireCurrent(User $user, string $key): void
    {
        $resolved = $this->resolve($user);
        abort_if($resolved['currentStageKey'] !== $key, Response::HTTP_CONFLICT, 'STAGE_NOT_CURRENT');
    }

    private function requireSession(User $user): AcademicSession
    {
        return app(ApplicantSessionResolver::class)->requireSessionFor($user->id);
    }

    public function acknowledge(User $user, string $key): array
    {
        $step = $this->findStageOrFail($user, $key);
        abort_unless($step->stage_type === 'CONTENT', Response::HTTP_UNPROCESSABLE_ENTITY, 'WRONG_STAGE_TYPE');
        $this->requireCurrent($user, $key);
        $session = $this->requireSession($user);

        AdmissionStageProgress::query()->updateOrCreate(
            ['user_id' => $user->id, 'session_id' => $session->id, 'stage_key' => $key],
            ['step_id' => $step->id, 'status' => 'COMPLETED', 'data' => ['acknowledgedAt' => now()->toISOString()], 'completed_at' => now()]
        );

        $this->maybeCompleteAdmission($user);

        return $this->findInResolved($user, $key);
    }

    public function uploadDocuments(User $user, string $key, array $files): array
    {
        $step = $this->findStageOrFail($user, $key);
        abort_unless($step->stage_type === 'DOCUMENT_UPLOAD', Response::HTTP_UNPROCESSABLE_ENTITY, 'WRONG_STAGE_TYPE');
        $this->requireCurrent($user, $key);
        $session = $this->requireSession($user);

        $progress = AdmissionStageProgress::query()->firstOrNew(
            ['user_id' => $user->id, 'session_id' => $session->id, 'stage_key' => $key],
            ['step_id' => $step->id, 'status' => 'IN_PROGRESS', 'data' => ['documents' => []]]
        );
        $applicationId = AdmissionApplication::query()->where('user_id', $user->id)->value('id');
        abort_if($applicationId === null, Response::HTTP_CONFLICT, 'STAGE_NOT_CURRENT: no admission application exists yet for this user.');

        $existing = collect($progress->data['documents'] ?? [])->keyBy('key');

        foreach ($files as $docKey => $file) {
            $stored = \App\Modules\Document\Services\DocumentStorage::store($file, "admission-stages/{$user->id}/{$key}", $docKey . '_' . $file->getClientOriginalName());
            $document = ApplicationDocument::query()->create([
                'application_id' => $applicationId,
                'document_type' => "stage:{$key}:{$docKey}",
                'file_path' => $stored,
                'file_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
            ]);
            $existing->put($docKey, ['key' => $docKey, 'documentId' => $document->id, 'fileName' => $file->getClientOriginalName()]);
        }

        $progress->data = ['documents' => $existing->values()->all()];
        $progress->step_id = $step->id;
        $progress->save();

        $this->maybeCompleteAdmission($user);

        return $this->findInResolved($user, $key);
    }

    public function deleteDocument(User $user, string $key, string $docKey): array
    {
        $step = $this->findStageOrFail($user, $key);
        abort_unless($step->stage_type === 'DOCUMENT_UPLOAD', Response::HTTP_UNPROCESSABLE_ENTITY, 'WRONG_STAGE_TYPE');
        $session = $this->requireSession($user);

        $progress = AdmissionStageProgress::query()->where('user_id', $user->id)->where('session_id', $session->id)->where('stage_key', $key)->first();
        if ($progress !== null) {
            $existing = collect($progress->data['documents'] ?? []);
            $target = $existing->firstWhere('key', $docKey);
            if ($target !== null && ! empty($target['documentId'])) {
                ApplicationDocument::query()->where('id', $target['documentId'])->delete();
            }
            $progress->data = ['documents' => $existing->reject(fn($d) => $d['key'] === $docKey)->values()->all()];
            $progress->save();
        }

        return $this->findInResolved($user, $key);
    }

    public function initiatePayment(User $user, string $key, ?float $amount): array
    {
        $step = $this->findStageOrFail($user, $key);
        abort_unless($step->stage_type === 'PAYMENT', Response::HTTP_UNPROCESSABLE_ENTITY, 'WRONG_STAGE_TYPE');
        $this->requireCurrent($user, $key);

        $feeMajorProgramId = $this->resolveFeeMajorProgramId($user);
        $config = $step->config ?? [];
        $feeType = $this->resolveFeeType($config, $feeMajorProgramId);
        abort_if($feeType === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No fee type configured for this stage.');

        // Direct entry and transfer (2026-11-28): no acceptance or tuition payment until an admin approved the qualification.
        if (in_array($feeType->category, ['ACCEPTANCE', 'TUITION'], true)) {
            $verification = EntryVerificationService::statusFor(AdmissionProgramChoice::currentFor($user->id));
            if ($verification !== null && $verification['status'] !== 'APPROVED') {
                abort(Response::HTTP_CONFLICT, $verification['status'] === 'REJECTED'
                    ? 'ENTRY_VERIFICATION_REJECTED: Your qualification was not accepted'.($verification['note'] ? " ({$verification['note']})" : '').'. Change your programme choice or entry mode to continue.'
                    : 'ENTRY_VERIFICATION_PENDING: An admin is checking your direct entry / transfer qualification. You can pay once it is approved.');
            }
        }

        if ($amount !== null) {
            [, $state] = $this->resolvePayment($user, $config, $feeMajorProgramId);
            abort_if($amount < $state['minimumPayable'], Response::HTTP_UNPROCESSABLE_ENTITY, 'AMOUNT_BELOW_MINIMUM');
        }

        // A26 fix, root cause confirmed via reproduction: $feeType above is
        // already the correct, specific row — resolved by feeTypeId, or by
        // feeCategory (APPLICATION/ACCEPTANCE stay permanently institution-
        // wide per A12, everything else can be major-program-scoped).
        // PaymentService::initiateForFeeType() instead re-derived the
        // FeeType from scratch by re-matching $feeType->name against a
        // hardcoded 3-name whitelist (Application/Acceptance/Tuition Fee)
        // via categoryFor() — any other name (a custom-labeled step like
        // Certificate's "Access Fee", or simply a real fee type not spelled
        // exactly one of those 3 strings) fell through to categoryFor()'s
        // 'OTHER' default, failed to re-match the row we'd already found,
        // and silently auto-created a SECOND, wrong FeeType row with
        // amount = DEFAULT_AMOUNTS[$name] ?? 0 — i.e. amount 0 for anything
        // outside that whitelist. That 0 then reached
        // CredoGatewayClient::request(), where `array_filter($params)`
        // (PHP's default falsy-filter) stripped the `amount` key entirely
        // since 0 is falsy, Credo's API rejected the now-malformed request,
        // and the resulting RuntimeException propagated uncaught — the
        // exact generic 500 both applicants hit. Reproduced and confirmed
        // both halves locally (wrong FeeType + amount 0 under the old path;
        // real FeeType + real amount under this fix) before this was
        // written. Going straight to the already-resolved FeeType's own id
        // sidesteps the whole name-based re-derivation.
        $invoice = self::withCurrentPrice($this->feeGenerator->createInvoiceIfMissing($user->id, $feeType->id, $feeType->session_id, $user->id, now()->addDays(14)->toDateString()), $feeType);
        $outstanding = (float) $invoice->amount - (float) $invoice->amount_paid;

        $result = $this->payments->initiatePayment($user, [
            'invoiceId' => $invoice->id,
            'amount' => $amount ?? $outstanding,
            'method' => 'GATEWAY',
            'callbackUrl' => null,
            'cardData' => null,
            'redirectUrl' => null,
        ]);

        // Added 2026-09-16, direct request: the applicant should always be
        // able to see which program a payment is for, not just the fee
        // name — sourced from the same $feeType already resolved above
        // (the correct, majorProgramId-scoped one), not re-derived.
        $result['majorProgramId'] = $feeType->major_program_id;
        $result['majorProgramName'] = $feeType->majorProgram?->name;

        return $result;
    }

    private function findInResolved(User $user, string $key): array
    {
        $resolved = $this->resolve($user);

        return collect($resolved['stages'])->firstWhere('key', $key);
    }

    private static function withCurrentPrice(?Invoice $invoice, FeeType $feeType): ?Invoice
    {
        return $invoice?->followCurrentPrice($feeType);
    }
}
