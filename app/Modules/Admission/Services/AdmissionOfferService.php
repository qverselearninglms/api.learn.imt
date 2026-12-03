<?php

namespace App\Modules\Admission\Services;

use App\Models\Admission\Admission;
use App\Models\Admission\AdmissionApplication;
use App\Models\Notification\NotificationTemplate;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Fee\Services\PaymentService;
use App\Modules\Admission\Services\AdmissionStageProgressService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * admission_workflow.md §3-4. Offer creation, bulk creation, accept/decline.
 */
class AdmissionOfferService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly AuditService $audit,
        private readonly NotificationService $notification,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createOffer(array $payload, User $admin): Admission
    {
        /** @var AdmissionApplication|null $application */
        $application = AdmissionApplication::query()->find($payload['applicationId']);

        abort_if($application === null, Response::HTTP_NOT_FOUND, 'Application not found.');
        abort_unless($application->status === 'approved', Response::HTTP_BAD_REQUEST, 'Only approved applications can receive an offer.');

        if (Admission::query()->where('application_id', $application->id)->exists()) {
            throw new HttpException(Response::HTTP_CONFLICT, 'An admission offer already exists for this application.');
        }

        $admission = Admission::query()->create([
            'application_id' => $application->id,
            // matric_number stays null until StudentCreationService::generateMatricNumber()
            // sets it at Student-creation time — see admissions.matric_number nullable migration.
            //
            // Bug fixed 2026-09-17, direct product instruction, confirmed
            // live: "The admission number has already been taken." on a
            // real submission. Root cause: admissionNumber was entirely
            // CLIENT-supplied (a required + Rule::unique field on
            // CreateAdmissionRequest) — nothing server-side ever generated
            // it, unlike application_number (generateApplicationNumber(),
            // below). Whatever generated it client-side wasn't reliably
            // collision-free (two admins working concurrently, or a
            // client-side "next number" guess going stale). Now generated
            // here the same safe way application_number already is —
            // $payload['admissionNumber'] is accepted but ignored, kept
            // only so an unchanged frontend payload doesn't 422 on an
            // unexpected key.
            'admission_number' => $this->generateAdmissionNumber(),
            'program_id' => $payload['programId'],
            // A direct entry applicant starts at the direct entry level (2026-12-02).
            'level_id' => app(EntryLevelResolver::class)->atLeastDirectEntry(
                isset($payload['levelId']) ? (int) $payload['levelId'] : null,
                $application->entry_mode,
                \App\Models\Academic\Program::query()->find($payload['programId']),
            ),
            'session_id' => $payload['sessionId'] ?? null,
            // Program Structure Depth, API_CONTRACTS.md §1 — exactly one of
            // (levelId+sessionId) / cohortId is ever non-null, enforced by
            // CreateAdmissionRequest::validateProgramStructureFields()
            // before this runs.
            'cohort_id' => $payload['cohortId'] ?? null,
            'admission_date' => $payload['admissionDate'],
            'admission_type' => $payload['admissionType'],
            'status' => 'OFFERED',
            'expiry_date' => $payload['expiryDate'] ?? null,
            'created_by' => $admin->id,
        ]);

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'CREATE',
            'entityType' => 'Admission',
            'entityId' => $admission->id,
            'newValues' => ['applicationId' => $application->id, 'admissionNumber' => $admission->admission_number],
        ]);
        Log::info('Admission offer created', ['adminId' => $admin->id, 'applicationId' => $application->id, 'admissionId' => $admission->id]);

        try {
            $applicant = User::query()->find($application->user_id);

            if ($applicant instanceof User) {
                $this->notification->send([
                    'userId' => $applicant->id,
                    'channel' => 'IN_APP',
                    'subject' => 'Admission Offer Ready',
                    'body' => sprintf('Congratulations! Your admission offer (%s) is ready for review.', $admission->admission_number),
                ], $admin);

                $this->sendOfferEmail($admission, $applicant, $admin);
            }
        } catch (Throwable $e) {
            Log::warning('Admission offer notification failed', ['applicationId' => $application->id, 'admissionId' => $admission->id, 'error' => $e->getMessage()]);
        }

        return $admission;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array{applicationId: int, success: bool, admission?: Admission, error?: string}>
     */
    public function bulkCreate(array $items, User $admin): array
    {
        $results = [];

        foreach ($items as $item) {
            try {
                $results[] = [
                    'applicationId' => $item['applicationId'],
                    'success' => true,
                    'admission' => $this->createOffer($item, $admin),
                ];
            } catch (HttpException $e) {
                $results[] = [
                    'applicationId' => $item['applicationId'],
                    'success' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    public function accept(Admission $admission, User $user): Admission
    {
        $admission->loadMissing('application.program');

        abort_unless($admission->application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'This offer does not belong to you.');

        if ($admission->status === 'OFFERED' && $admission->expiry_date !== null && $admission->expiry_date->isPast()) {
            $admission->update(['status' => 'EXPIRED']);
        }

        abort_unless($admission->status === 'OFFERED', Response::HTTP_BAD_REQUEST, 'This offer is not in a state that can be accepted.');

        return DB::transaction(function () use ($admission, $user): Admission {
            $admission->update(['status' => 'ACCEPTED']);
            // payment_workflow.md §1 Step 2: acceptance-fee invoice creation is owned
            // by the Payment module, triggered here (AdmissionService.acceptOffer).
            //
            // Bug fixed 2026-09-16, confirmed live: this used to run
            // unconditionally for every accepted offer, regardless of
            // whether the applicant's own major program actually has an
            // ACCEPTANCE-category PAYMENT stage in its resolved PROCESS
            // sequence — Foundational Programmes doesn't (confirmed via
            // its live effective steps: CHOICE_PROGRAM ->
            // APPLICATION_PAYMENT -> APPLICATION_FORM -> ADMISSION_STATUS
            // -> TUITION_PAYMENT -> COMPLETED, no Acceptance stage at
            // all), so a real Foundational student ended up with a
            // permanently-pending ₦30,000 "Acceptance Fee" invoice they
            // were never actually asked to pay and which never appears on
            // any stage they can act on. Now only creates it when the
            // applicant's own resolved sequence genuinely has that stage.
            if ($this->hasAcceptanceFeeStage($admission->application)) {
                $this->payments->createAcceptanceFeeInvoice($user, $admission->created_by);
            }

            $this->audit->log([
                'userId' => $user->id,
                'action' => 'UPDATE',
                'entityType' => 'Admission',
                'entityId' => $admission->id,
                'oldValues' => ['status' => 'OFFERED'],
                'newValues' => ['status' => 'ACCEPTED'],
            ]);
            Log::info('Admission offer accepted', ['userId' => $user->id, 'admissionId' => $admission->id]);

            // §4.4/A31, added 2026-09-22 — a DECISION stage completing is
            // one of the events that can push an applicant's resolved
            // sequence to its COMPLETE stage (e.g. a program whose only
            // remaining step after Decision is something other than a
            // payment). Resolved lazily via the container, not constructor-
            // injected — AdmissionStageProgressService already depends on
            // PaymentService, which this class also depends on; injecting
            // it here directly is safe (no cycle back to this class), but
            // lazy resolution keeps this class's own dependency list
            // unchanged for a check that's genuinely a side effect, not a
            // core part of what accept() does.
            try {
                app(AdmissionStageProgressService::class)->maybeCompleteAdmission($user);
            } catch (Throwable $e) {
                Log::warning('Admission completion check failed after offer acceptance', ['userId' => $user->id, 'error' => $e->getMessage()]);
            }

            return $admission->fresh();
        });
    }

    /**
     * See the comment at this method's only call site (accept()) for the
     * full story. $application->program is expected loaded by the caller.
     */
    /**
     * Mirrors ApplicationService::generateApplicationNumber()'s exact
     * pattern (same prefix-plus-year-plus-padded-sequence scheme, same
     * read-then-increment approach, same accepted risk under heavy
     * concurrency this codebase already lives with for application
     * numbers) — added 2026-09-17 so admission_number is finally
     * generated the same safe way, never client-supplied.
     */
    private function generateAdmissionNumber(): string
    {
        $prefix = 'ADM-' . now()->year . '-';

        $last = Admission::query()
            ->where('admission_number', 'like', $prefix . '%')
            ->orderByDesc('admission_number')
            ->value('admission_number');

        $nextSeq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $nextSeq, 5, '0', STR_PAD_LEFT);
    }

    private function hasAcceptanceFeeStage(AdmissionApplication $application): bool
    {
        $majorProgramId = $application->program?->major_program_id;
        $steps = app(AdmissionStepService::class)->resolveEffective('PROCESS', $application->program_id, $majorProgramId);

        return $steps->contains(
            fn($step) => $step->stage_type === 'PAYMENT' && ($step->config['feeCategory'] ?? null) === 'ACCEPTANCE'
        );
    }

    /**
     * tutor_onboarding_workflow.md's sendOnboardingEmail() pattern, reused
     * here: template resolved by name, IN_APP failures above must not block
     * this — this has its own try/catch so an email outage never rolls
     * back the offer itself (same "no minimum" lesson as payment_workflow.md).
     *
     * Real gap found 2026-09-10: this previously skipped the email
     * entirely (just a log line, no send at all) whenever no
     * admission_offer_email template existed — confirmed in production
     * this session that it never did, so this email had never actually
     * gone out despite the code otherwise being correct. Falls back to a
     * direct subject/body (NotificationService::resolveContent() only
     * uses the template when subject/body are both empty) so the email
     * always sends; an admin can still create the template later to
     * customize the copy, and it'll be preferred the moment it exists.
     */
    private function sendOfferEmail(Admission $admission, User $applicant, User $admin): void
    {
        $admission->loadMissing('program');
        $templateId = NotificationTemplate::query()->where('name', 'admission_offer_email')->value('id');

        [$subject, $body] = $templateId !== null ? ['', ''] : [
            'Your Admission Offer',
            sprintf(
                "Congratulations! You have been offered admission.\n\nAdmission Number: %s\nProgramme: %s\nAdmission Type: %s\nAdmission Date: %s%s\n\nLog in to your portal account to review and accept this offer.",
                $admission->admission_number,
                $admission->program?->name ?? 'N/A',
                $admission->admission_type,
                $admission->admission_date?->toDateString() ?? 'N/A',
                $admission->expiry_date !== null ? ("\nThis offer expires on: " . $admission->expiry_date->toDateString()) : ''
            ),
        ];

        $this->notification->send([
            'userId' => $applicant->id,
            'templateId' => $templateId,
            'subject' => $subject,
            'body' => $body,
            'channel' => 'EMAIL',
            'variables' => [
                'admissionNumber' => $admission->admission_number,
                'programName' => $admission->program?->name,
                'admissionType' => $admission->admission_type,
                'admissionDate' => $admission->admission_date?->toDateString(),
                'expiryDate' => $admission->expiry_date?->toDateString(),
            ],
        ], $admin);
    }

    public function decline(Admission $admission, User $user): Admission
    {
        $admission->loadMissing('application');

        abort_unless($admission->application->user_id === $user->id, Response::HTTP_FORBIDDEN, 'This offer does not belong to you.');
        abort_unless($admission->status === 'OFFERED', Response::HTTP_BAD_REQUEST, 'This offer is not in a state that can be declined.');

        $admission->update(['status' => 'DECLINED']);

        $this->audit->log([
            'userId' => $user->id,
            'action' => 'UPDATE',
            'entityType' => 'Admission',
            'entityId' => $admission->id,
            'oldValues' => ['status' => 'OFFERED'],
            'newValues' => ['status' => 'DECLINED'],
        ]);
        Log::info('Admission offer declined', ['userId' => $user->id, 'admissionId' => $admission->id]);

        return $admission->fresh();
    }
}
