<?php

namespace App\Modules\Fee\Services;

use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGatewayLog;
use App\Models\Payment\PaymentTransaction;
use App\Models\Admission\Admission;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Contracts\MultiChannelPaymentGatewayContract;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * fee_workflow.md. Owns invoice cancel/waive, payment gateway initiation and
 * verification, and the post-payment hooks that cascade Application Fee ->
 * (frontend unlock) -> Acceptance Fee. Student record creation/Moodle sync
 * moved to AdmissionStageProgressService::maybeCompleteAdmission() (called
 * from here via checkAdmissionCompletion()) as of 2026-09-22, §4.4/A31 —
 * driven by the applicant's own resolved admission sequence rather than a
 * fixed "this invoice's FeeType is named Tuition Fee" assumption.
 */
class PaymentService
{
    public const APPLICATION_FEE = 'Application Fee';
    public const ACCEPTANCE_FEE = 'Acceptance Fee';
    public const TUITION_FEE = 'Tuition Fee';

    private const DEFAULT_AMOUNTS = [
        self::APPLICATION_FEE => 10000.00,
        self::ACCEPTANCE_FEE => 30000.00,
        self::TUITION_FEE => 195000.00,
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly NotificationService $notification,
        private readonly FeeGeneratorService $feeGenerator,
        private readonly PaymentGatewayResolver $gateways,
        private readonly \App\Modules\Result\Services\PublishService $resultPublisher,
        private readonly GatewayAssignmentService $gatewayAssignments,
        private readonly SplitRuleService $splitRules,
    ) {
    }

    /**
     * Triggered by AdmissionOfferService::accept() — fee_workflow.md §3.
     */
    public function createAcceptanceFeeInvoice(User $user, int $issuedBy): Invoice
    {
        return $this->createInvoiceForFeeType($user, self::ACCEPTANCE_FEE, $issuedBy);
    }

    private function createTuitionInvoice(User $user, int $issuedBy): Invoice
    {
        return $this->createInvoiceForFeeType($user, self::TUITION_FEE, $issuedBy);
    }

    private function createInvoiceForFeeType(User $user, string $feeTypeName, int $issuedBy): Invoice
    {
        $category = $this->categoryFor($feeTypeName);
        $sessionId = $this->sessionIdFor($user);
        $feeType = FeeType::query()
            ->where('name', $feeTypeName)
            ->where('category', $category)
            ->where(function ($query) use ($sessionId) {
                $query->whereNull('session_id');

                if ($sessionId !== null) {
                    $query->orWhere('session_id', $sessionId);
                }
            })
            ->orderByRaw('CASE WHEN session_id IS NULL THEN 1 ELSE 0 END')
            ->first();

        if (!$feeType instanceof FeeType) {
            $feeType = FeeType::query()->create([
                'name' => $feeTypeName,
                'amount' => self::DEFAULT_AMOUNTS[$feeTypeName] ?? 0,
                'category' => $category,
                'session_id' => $category === 'TUITION' ? $sessionId : null,
                'is_recurring' => false,
                'is_active' => true,
                // Tuition is the one fee type meant to support paying in
                // installments, across every payment gateway (this check
                // in initiatePayment() runs before any gateway is even
                // contacted) — this create() path only ever fires when no
                // Tuition Fee row exists yet, so without this the very
                // first auto-created one would default to the DB's
                // allow_installments=false and silently block installments
                // until an admin manually toggled it.
                'allow_installments' => $feeTypeName === self::TUITION_FEE,
            ]);
        }

        $invoice = $this->feeGenerator->createInvoiceIfMissing($user->id, $feeType->id, $feeType->session_id, $issuedBy, now()->addDays(14)->toDateString());

        if ($invoice->wasRecentlyCreated) {
            try {
                $this->notification->send([
                    'userId' => $invoice->user_id,
                    'channel' => 'IN_APP',
                    'subject' => 'New invoice: ' . $feeType->name,
                    'body' => "A new invoice has been created for {$feeType->name} — ₦{$invoice->amount}.",
                ], $user);
            } catch (Throwable $e) {
                Log::warning('Notification failed for invoice creation', ['invoiceId' => $invoice->id, 'error' => $e->getMessage()]);
            }
        }

        return $invoice;
    }

    private function sessionIdFor(User $user): ?int
    {
        $student = $user->relationLoaded('student')
            ? $user->student
            : $user->student()->with('admission')->first();

        if ($student?->admission?->session_id !== null) {
            return (int) $student->admission->session_id;
        }

        $sessionId = Admission::query()
            ->whereHas('application', fn ($query) => $query->where('user_id', $user->id))
            ->whereIn('status', ['OFFERED', 'ACCEPTED'])
            ->latest('id')
            ->value('session_id');

        return $sessionId !== null ? (int) $sessionId : null;
    }

    private function categoryFor(string $feeTypeName): string
    {
        return match ($feeTypeName) {
            self::APPLICATION_FEE => 'APPLICATION',
            self::ACCEPTANCE_FEE => 'ACCEPTANCE',
            self::TUITION_FEE => 'TUITION',
            default => 'OTHER',
        };
    }

    public function cancelInvoice(Invoice $invoice, int $cancelledBy): Invoice
    {
        abort_if(in_array($invoice->status, ['PAID', 'CANCELLED', 'WAIVED'], true), Response::HTTP_BAD_REQUEST, 'This invoice cannot be cancelled.');

        $old = $invoice->only(['status']);
        $invoice->update(['status' => 'CANCELLED']);

        $this->audit->log([
            'userId' => $cancelledBy,
            'action' => 'CANCEL',
            'entityType' => 'Invoice',
            'entityId' => $invoice->id,
            'oldValues' => $old,
            'newValues' => ['status' => 'CANCELLED'],
        ]);

        return $invoice->fresh();
    }

    /**
     * fee_workflow.md §7. Waiving does not delete/cancel the invoice; it
     * remains visible with a distinct WAIVED status. Reason is recorded in
     * the audit trail per the workflow doc's own wording, not a new column.
     */
    /** A47 §11 — a reason is required; already PAID or CANCELLED is rejected. */
    public function waiveInvoice(Invoice $invoice, string $reason, int $waivedBy): Invoice
    {
        abort_if($invoice->status === 'PAID', Response::HTTP_BAD_REQUEST, 'A fully paid invoice cannot be waived.');
        abort_if($invoice->status === 'WAIVED', Response::HTTP_BAD_REQUEST, 'This invoice is already waived.');
        abort_if($invoice->status === 'CANCELLED', Response::HTTP_BAD_REQUEST, 'A cancelled invoice cannot be waived.');

        $old = $invoice->only(['status']);
        $invoice->update(['status' => 'WAIVED', 'waived_by' => $waivedBy, 'waived_at' => now(), 'waiver_reason' => $reason]);

        $this->audit->log([
            'userId' => $waivedBy,
            'action' => 'WAIVE',
            'entityType' => 'Invoice',
            'entityId' => $invoice->id,
            'oldValues' => $old,
            'newValues' => ['status' => 'WAIVED', 'reason' => $reason],
        ]);

        $this->releaseWithheldResults($invoice);
        // A waived invoice counts as paid for exam clearance.
        $this->notifyExamClearance((int) $invoice->id);
        // ... and as paid for a registration fee (2026-12-05).
        app(\App\Modules\Enrollment\Services\RegistrationFeeService::class)->onInvoiceSettled($invoice->fresh());

        return $invoice->fresh();
    }

    /**
     * fee_workflow.md §5 — for an invoice already resolved/created, start a
     * payment attempt. Non-GATEWAY methods (bank transfer, USSD) return no
     * checkout URL and are confirmed later by an admin via verify().
     *
     * @return array{paymentId: int, referenceNumber: string, checkoutUrl: ?string, virtualAccount: ?array, bankAccount: ?array, otpRequired: bool, authUrl: ?string, status: string, gateway: ?string}
     */
    /**
     * What the gateway is told besides the amount (2026-11-25): the payer's
     * phone, the fee type's own service code, and who paid for what (shown
     * on the gateway's dashboard).
     *
     * @return array{phone: string|null, serviceCode: string|null, metadata: list<array{name: string, value: string}>}
     */
    private function gatewayDetails(Invoice $invoice, User $actor): array
    {
        $invoice->loadMissing('feeType', 'student');
        $session = $invoice->session_id !== null ? \App\Models\Academic\AcademicSession::query()->whereKey($invoice->session_id)->value('name') : null;
        $fields = array_filter([
            'Fee' => $invoice->feeType?->name,
            'Category' => $invoice->feeType?->category,
            'Session' => $session,
            'Invoice' => $invoice->invoice_number,
            'Matric number' => $invoice->student?->matric_number,
            'Portal user' => (string) $actor->id,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'phone' => $actor->phone_number ?: null,
            'serviceCode' => $invoice->feeType?->credo_service_code ?: null,
            'metadata' => array_map(fn ($k, $v) => ['name' => $k, 'value' => (string) $v], array_keys($fields), $fields),
        ];
    }

    public function initiatePayment(User $actor, array $payload): array
    {
        /** @var Invoice $invoice */
        $invoice = Invoice::query()->with('feeType')->findOrFail($payload['invoiceId']);

        abort_unless(
            $actor->hasAnyRole(['admin', 'staff']) || $invoice->user_id === $actor->id,
            Response::HTTP_FORBIDDEN,
            'This invoice does not belong to you.'
        );

        // Double-payment guard (2026-10-10), step 1: before anything new is
        // started, ask the gateway about any attempt still open on this
        // invoice — a payer whose connection dropped after paying must be
        // told "already paid", never handed a second payable link.
        $isGatewayRequest = in_array($payload['method'], Payment::GATEWAY_METHODS, true);
        if ($isGatewayRequest) {
            $this->settleOpenAttempts($invoice);
            $invoice->refresh();
        }
        if ($invoice->status === 'PAID') {
            return $this->alreadyPaidResult($invoice);
        }

        abort_if(in_array($invoice->status, ['PAID', 'CANCELLED', 'WAIVED'], true), Response::HTTP_BAD_REQUEST, 'This invoice cannot accept new payments.');

        $outstanding = (float) $invoice->amount - (float) $invoice->amount_paid;
        $amount = (float) $payload['amount'];

        if ($invoice->feeType->allow_installments) {
            abort_unless($amount > 0 && $amount <= $outstanding, Response::HTTP_UNPROCESSABLE_ENTITY, 'Amount must be greater than 0 and not exceed the outstanding balance.');
        } else {
            abort_unless(abs($amount - $outstanding) < 0.01, Response::HTTP_UNPROCESSABLE_ENTITY, 'This fee does not support installments — amount must equal the full outstanding balance.');
        }

        return DB::transaction(function () use ($invoice, $payload, $amount, $actor, $isGatewayRequest): array {
            // Step 2: lock the invoice row. Two concurrent "Pay" requests for
            // the same invoice (double click, two tabs, a client retry) now run
            // one after the other, and the second sees the first's attempt.
            /** @var Invoice $invoice */
            $invoice = Invoice::query()->with('feeType')->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === 'PAID') {
                return $this->alreadyPaidResult($invoice);
            }

            if ($isGatewayRequest) {
                $open = Payment::query()->where('invoice_id', $invoice->id)->where('status', 'PENDING')
                    ->whereIn('method', Payment::GATEWAY_METHODS)->orderByDesc('id')->get();

                // Step 3: the same attempt is still open and valid → hand back its link.
                $reusable = $open->first(fn (Payment $p) => $p->isReusableAttempt() && $p->method === $payload['method'] && abs((float) $p->amount - $amount) < 0.01);
                if ($reusable !== null) {
                    Log::channel('payments')->info('Open payment attempt reused instead of starting a new one', ['paymentId' => $reusable->id, 'reference' => $reusable->reference_number, 'invoiceId' => $invoice->id]);
                    PaymentGatewayLog::record(['payment_id' => $reusable->id, 'gateway' => $reusable->gateway, 'event_type' => 'PAYMENT_ATTEMPT_REUSED', 'source' => 'initiate', 'reference_number' => $reusable->reference_number, 'message' => 'Payer retried while this attempt was still open; its checkout link was returned again.']);

                    return $this->attemptResult($reusable, reused: true);
                }

                // Step 4: anything else still open (expired link, different
                // amount/method) is superseded. If it is somehow paid later
                // anyway, verifyPayment() completes it and flags the overpayment.
                foreach ($open as $stale) {
                    $stale->update(['status' => 'SUPERSEDED', 'review_reason' => 'SUPERSEDED_BY_NEW_ATTEMPT']);
                    Log::channel('payments')->info('Open payment attempt superseded by a new attempt', ['paymentId' => $stale->id, 'reference' => $stale->reference_number, 'invoiceId' => $invoice->id]);
                    PaymentGatewayLog::record(['payment_id' => $stale->id, 'gateway' => $stale->gateway, 'event_type' => 'PAYMENT_ATTEMPT_SUPERSEDED', 'source' => 'initiate', 'reference_number' => $stale->reference_number, 'message' => 'Replaced by a new attempt (link expired, or a different amount/method was requested).']);
                }
            }

            $reference = $this->generateReferenceNumber();
            $returnUrl = $this->resolveReturnUrl($payload['callbackUrl'] ?? null);
            $isGatewayMethod = in_array($payload['method'], ['GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD'], true);

            // Payment routing (proposal, 2026-09-29) §7 — resolved from the
            // invoice's own major program (student's program, else the
            // fee type's scope) -> that program's effective gateway -> the
            // institution default, instead of one global "active gateway".
            // Never resolved by whatever happens to be active for a
            // non-gateway method (bank transfer/USSD confirmed manually).
            //
            // Guarded by Schema::hasTable() rather than assumed: the new
            // payment_gateways/major_program_gateway_assignments tables
            // and payments.gateway_id/split_snapshot columns all ship in
            // the SAME migration batch (2026_10_01_*) — this codebase's
            // migrations can't be run from inside this session (blocked
            // by the harness's own production-deploy guard), so this path
            // must keep working identically to before until an admin runs
            // `php artisan migrate` themselves. Once migrated, this
            // condition is permanently true and the branch below never
            // runs again.
            $routingMigrated = \Illuminate\Support\Facades\Schema::hasTable('payment_gateways');

            $resolvedGateway = $isGatewayMethod && $routingMigrated ? $this->gatewayAssignments->resolveForInvoice($invoice) : null;
            if ($isGatewayMethod && $routingMigrated && $resolvedGateway === null) {
                throw \App\Modules\Fee\Exceptions\PaymentRoutingException::make('GATEWAY_NOT_CONFIGURED', 'No payment gateway is configured and ready for this invoice.', [], Response::HTTP_BAD_GATEWAY);
            }

            // Live/test guard (2026-10-10): a TEST gateway (Credo demo base
            // URL, or environment TEST) sends payers to a demo checkout where
            // no real money moves — yet a demo "success" would mark the invoice
            // PAID. Refused in production unless deliberately allowed.
            $isTestMode = $resolvedGateway?->isTestMode() ?? false;
            if ($resolvedGateway?->testPaymentsBlocked() ?? false) {
                Log::channel('payments')->critical('Payment refused: gateway is in TEST mode on a production server', ['gatewayId' => $resolvedGateway->id, 'invoiceId' => $invoice->id, 'labelledEnvironment' => $resolvedGateway->environment, 'effectiveEnvironment' => $resolvedGateway->effectiveEnvironment()]);
                PaymentGatewayLog::record(['gateway' => $resolvedGateway->provider, 'event_type' => 'GATEWAY_TEST_MODE_BLOCKED', 'source' => 'initiate', 'message' => "Gateway {$resolvedGateway->id} ({$resolvedGateway->display_name}) is in TEST mode; payments are refused on production until live credentials are set, or test payments are allowed on the gateway."]);

                throw \App\Modules\Fee\Exceptions\PaymentRoutingException::make('GATEWAY_IN_TEST_MODE', 'Online payment is temporarily unavailable. Please try again later.', [], Response::HTTP_SERVICE_UNAVAILABLE);
            }
            // Pre-migration fallback — the exact mechanism this replaces.
            $gatewayName = $isGatewayMethod ? ($resolvedGateway?->provider ?? ($routingMigrated ? null : $this->gateways->activeGatewayName())) : null;

            // Resolved unconditionally (not just for a gateway method) —
            // the bank-transfer settlement-account lookup just below
            // needs it too, same resolution InvoiceController::
            // serialize() already uses (student's program first, the fee
            // type's own scope as fallback).
            $invoice->loadMissing('student.program');
            $majorProgramId = $invoice->student?->program?->major_program_id ?? $invoice->feeType?->major_program_id;

            $splitSnapshot = null;
            if ($routingMigrated && $resolvedGateway !== null) {
                $splitRule = $majorProgramId !== null ? $this->splitRules->resolveForInvoice($invoice, $majorProgramId) : null;
                $splitSnapshot = $this->splitRules->buildSnapshot($splitRule, $resolvedGateway, $amount);
            }

            // Payment routing (proposal, 2026-09-29) §4 / B30 item 5
            // follow-up (found live 2026-10-02) — the student payment
            // screen had a hardcoded, fake "university bank account"
            // placeholder for offline BANK_TRANSFER, since no endpoint
            // ever gave a real one. Resolved the same most-specific-
            // plus-institution-wide way every other majorProgramId-scoped
            // resource in this codebase works: the invoice's own major
            // program's active settlement account, else the institution-
            // wide one (majorProgramId: null), else none at all (null —
            // never a fabricated fallback).
            $bankAccount = null;
            if ($payload['method'] === 'BANK_TRANSFER' && $routingMigrated) {
                $account = \App\Models\Payment\SettlementAccount::query()
                    ->where('is_active', true)
                    ->where(fn ($q) => $majorProgramId !== null ? $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id') : $q->whereNull('major_program_id'))
                    ->orderByRaw('major_program_id IS NULL') // the program-specific account wins over the institution-wide one when both exist.
                    ->first();

                if ($account !== null) {
                    $bankAccount = ['bank' => $account->bank_name, 'accountName' => $account->account_name, 'accountNumber' => $account->account_number];
                }
            }

            $paymentAttributes = [
                'invoice_id' => $invoice->id,
                'amount' => $amount,
                'method' => $payload['method'],
                'gateway' => $gatewayName,
                'reference_number' => $reference,
                'return_url' => $returnUrl,
                'status' => 'PENDING',
                // Set when the payment completes, not when it starts (2026-10-10).
                'paid_at' => null,
                'expires_at' => $isGatewayMethod ? now()->addMinutes(Payment::ATTEMPT_TTL_MINUTES) : null,
                'is_test_mode' => $isTestMode,
            ];
            // Only set once the columns exist (see $routingMigrated's own comment above) —
            // Eloquent's create() would otherwise try to INSERT an unknown column.
            if ($routingMigrated) {
                $paymentAttributes['gateway_id'] = $resolvedGateway?->id;
                $paymentAttributes['split_snapshot'] = $splitSnapshot;
            }

            /** @var Payment $payment */
            $payment = Payment::query()->create($paymentAttributes);

            PaymentTransaction::query()->create([
                'payment_id' => $payment->id,
                'transaction_ref' => $reference,
                'amount' => $amount,
                'status' => 'initiated',
                'processed_at' => now(),
                'created_at' => now(),
            ]);

            $checkoutUrl = null;
            $virtualAccount = null;
            $otpRequired = false;
            $authUrl = null;

            if ($gatewayName !== null) {
                // The gateway's own callbackUrl/returnUrl is always our own
                // backend callback endpoint, never the frontend directly —
                // that endpoint re-verifies server-side against the gateway
                // before forwarding the browser on to $returnUrl. See
                // PaymentController::callback(). Whichever gateway is
                // ACTIVE right now handles this call - verifyPayment() later
                // re-resolves by $payment->gateway (stored above), not by
                // whatever's active THEN, so a mid-flight switch never
                // breaks an already-initiated payment.
                $gateway = $resolvedGateway !== null ? $this->gateways->resolveGateway($resolvedGateway) : $this->gateways->resolve($gatewayName);
                $gatewayCallbackUrl = route('payments.callback', ['reference' => $reference]);

                if ($payload['method'] === 'GATEWAY') {
                    // Payment routing (proposal, 2026-09-29) §7 — only
                    // ever non-null for a Credo gateway with an applied
                    // split (see toCredoSplitConfiguration()'s own
                    // docblock on confidence level).
                    $splitConfiguration = $routingMigrated && $splitSnapshot !== null ? $this->splitRules->toCredoSplitConfiguration($splitSnapshot, $resolvedGateway) : null;

                    $result = $gateway->initializeCheckout(
                        $amount,
                        $reference,
                        $actor->email,
                        $gatewayCallbackUrl,
                        (string) $actor->first_name,
                        (string) $actor->last_name,
                        $payload['payType'] ?? null,
                        $splitConfiguration,
                        $this->gatewayDetails($invoice, $actor),
                    );
                    $checkoutUrl = $result['authorizeUrl'] ?: null;
                    $payment->update(array_filter([
                        'gateway_transaction_id' => $result['reference'] ?: null,
                        'checkout_url' => $checkoutUrl,
                        'gateway_service_code' => property_exists($gateway, 'lastServiceCode') ? $gateway->lastServiceCode : null,
                    ]));
                } elseif ($payload['method'] === 'GATEWAY_TRANSFER') {
                    abort_unless($gateway instanceof MultiChannelPaymentGatewayContract, Response::HTTP_UNPROCESSABLE_ENTITY, 'The active payment gateway does not support bank transfer.');

                    $result = $gateway->initializeTransfer($amount, $reference, $actor->email, (string) $actor->first_name, (string) $actor->last_name);
                    $virtualAccount = ['accountNumber' => $result['accountNumber'], 'accountName' => $result['accountName'], 'bank' => $result['bank']];
                } elseif ($payload['method'] === 'GATEWAY_CARD') {
                    abort_unless($gateway instanceof MultiChannelPaymentGatewayContract, Response::HTTP_UNPROCESSABLE_ENTITY, 'The active payment gateway does not support direct card payment.');

                    $result = $gateway->initializeCard(
                        $amount,
                        $reference,
                        $actor->email,
                        (string) $actor->first_name,
                        (string) $actor->last_name,
                        $payload['cardData'],
                        $payload['redirectUrl'] ?? $gatewayCallbackUrl,
                    );
                    $otpRequired = ($result['action'] ?? null) === 'OTP';
                    $authUrl = $result['authUrl'] ?? null;
                }
            }

            $this->audit->log([
                'userId' => $actor->id,
                'action' => 'PAYMENT_INITIATE',
                'entityType' => 'Payment',
                'entityId' => $payment->id,
                // Never includes cardData — only these fixed Payment columns.
                'newValues' => $payment->fresh()->only(['invoice_id', 'amount', 'method', 'gateway', 'reference_number', 'status']),
            ]);

            // On the dedicated 'payments' channel (config/logging.php) rather
            // than the default one — production's LOG_LEVEL is set to
            // 'error', which silently discards Log::info() on the default
            // channel, confirmed live by finding zero INFO/WARNING lines in
            // any recent production laravel-*.log despite real traffic.
            Log::channel('payments')->info('Payment initiated', ['invoiceId' => $invoice->id, 'paymentId' => $payment->id, 'amount' => $amount, 'method' => $payload['method']]);

            return [
                'paymentId' => $payment->id,
                'referenceNumber' => $reference,
                'checkoutUrl' => $checkoutUrl,
                'virtualAccount' => $virtualAccount,
                // Payment routing §4 / B30 item 5 follow-up — the
                // university's own real settlement account for an
                // offline BANK_TRANSFER, or null (never a placeholder)
                // when none is configured for this invoice's major
                // program or institution-wide.
                'bankAccount' => $bankAccount,
                'otpRequired' => $otpRequired,
                'authUrl' => $authUrl,
                'status' => 'PENDING',
                // Payment routing (proposal, 2026-09-29) §7 — the provider
                // string, same values as payments.gateway. The gateway
                // row's own id is never exposed to a student.
                'gateway' => $gatewayName,
                'alreadyPaid' => false,
                'reused' => false,
                'expiresAt' => $payment->fresh()->expires_at?->toISOString(),
            ];
        });
    }

    /**
     * Purpose-built wrappers for the admission payment journey (Student
     * Admission Progress spec §4) — resolves/creates the caller's invoice
     * for the named fee type, then initiates a gateway payment for either
     * the full outstanding balance (default) or, per §4a, a caller-supplied
     * partial $amount — installment eligibility is enforced by
     * initiatePayment()'s own allow_installments check below, the same
     * guard the generic POST /fees/payments/initiate endpoint already has,
     * so a partial amount against a non-installment fee type (Application/
     * Acceptance) is rejected there exactly as it already would be via
     * that endpoint, with no separate validation needed here.
     */
    public function initiateForFeeType(User $actor, string $feeTypeName, string $method, ?string $callbackUrl, ?float $amount = null, ?array $cardData = null, ?string $redirectUrl = null): array
    {
        $invoice = $this->createInvoiceForFeeType($actor, $feeTypeName, $actor->id);
        $outstanding = (float) $invoice->amount - (float) $invoice->amount_paid;

        return $this->initiatePayment($actor, [
            'invoiceId' => $invoice->id,
            'amount' => $amount ?? $outstanding,
            'method' => $method,
            'callbackUrl' => $callbackUrl,
            'cardData' => $cardData,
            'redirectUrl' => $redirectUrl,
        ]);
    }

    /**
     * fee_workflow.md §6 — the webhook is the source of truth; this is also
     * reused for the client-redirect / admin-manual-reconciliation path.
     * Idempotent: a second call for an already-COMPLETED payment short-circuits.
     * For a GATEWAY-method payment, the gateway is always re-verified
     * server-side — the caller's own claim of success/failure is never
     * trusted, whether that caller is the paying student or the webhook
     * payload. Non-GATEWAY (offline) methods have nothing to verify
     * server-side, so that path stays admin/staff-only and trusts an
     * explicit admin-supplied outcome, same as before this rewrite.
     *
     * $actor is null only for the trusted, signature-verified webhook path
     * (FeeController::webhook() never has a JWT-authenticated user) — the
     * ownership check below is skipped in that case since the signature
     * check already authorized the call.
     *
     * $source distinguishes WHO/WHAT actually triggered this call — added
     * 2026-09-22 per direct request ("I want to be sure we have the
     * webhook configured perfectly... showing the interaction pattern").
     * $actor being null was previously the only signal available, but it's
     * null from THREE distinct call sites (the browser-redirect callback,
     * the Credo webhook, and the FCMB webhook alike) — insufficient on its
     * own to tell "the gateway called us" apart from "the payer's browser
     * came back and we re-verified for them". Every call site below now
     * passes its own real source explicitly.
     *
     * @param array<string, mixed> $clientPayload
     */
    public function verifyPayment(string $reference, array $clientPayload, ?User $actor, string $source = 'manual', bool $gatewayReportedFailure = false, ?array $prefetchedGatewayResult = null): array
    {
        /** @var Payment|null $payment */
        $payment = Payment::query()->where('reference_number', $reference)->first();

        if ($payment === null) {
            if ($source === 'webhook') {
                PaymentGatewayLog::record([
                    'payment_id' => null,
                    'gateway' => null,
                    'event_type' => 'VERIFY_PAYMENT_NOT_FOUND',
                    'source' => $source,
                    'reference_number' => $reference,
                    'message' => 'No Payment row matches this reference.',
                ]);
            }

            throw new HttpException(Response::HTTP_NOT_FOUND, 'Payment not found.');
        }

        $payment->loadMissing('invoice');

        if ($actor !== null) {
            $actor->loadMissing('roles');

            abort_unless(
                $actor->hasAnyRole(['admin', 'staff']) || $payment->invoice->user_id === $actor->id,
                Response::HTTP_FORBIDDEN,
                'This payment does not belong to you.'
            );
        }

        // The single clearest "did the gateway's webhook ever reach us for
        // THIS payment at all" signal — set once, on first arrival,
        // regardless of what happens next (a rejected re-verify or a race
        // against an already-completed payment still means the call itself
        // genuinely arrived).
        if ($source === 'webhook' && $payment->webhook_received_at === null) {
            $payment->update(['webhook_received_at' => now()]);
        }

        PaymentGatewayLog::record([
            'payment_id' => $payment->id,
            'gateway' => $payment->gateway,
            'event_type' => 'VERIFY_REQUESTED',
            'source' => $source,
            'reference_number' => $reference,
            'gateway_transaction_id' => $payment->gateway_transaction_id,
        ]);

        if ($payment->status === 'COMPLETED') {
            PaymentGatewayLog::record([
                'payment_id' => $payment->id,
                'gateway' => $payment->gateway,
                'event_type' => 'VERIFY_DUPLICATE_IGNORED',
                'source' => $source,
                'reference_number' => $reference,
                'message' => 'Payment was already COMPLETED before this verify call — likely a retried webhook or a repeat redirect/manual check.',
            ]);

            return $this->verifyResult($payment);
        }

        // REVIEW / REVERSED / REFUNDED are settled by an admin, never by an automatic re-check (2026-10-10).
        if (in_array($payment->status, ['REVIEW', 'REVERSED', 'REFUNDED'], true)) {
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'VERIFY_TERMINAL_IGNORED', 'source' => $source, 'reference_number' => $reference, 'message' => "Payment is {$payment->status}; automatic re-checks don't change it."]);

            return $this->verifyResult($payment);
        }

        if (in_array($payment->method, ['GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD'], true)) {
            // Resolved by the gateway THIS payment was actually started on
            // (stored at initiate() time), never by whichever gateway is
            // active right now - a mid-flight switch must never send a
            // Credo-initiated payment's reference to FCMB's verify
            // endpoint or vice versa. Falls back to Credo for any row that
            // predates the gateway column (every payment before this
            // session's FCMB integration only ever went through Credo).
            // $payment->method is passed through so FcmbGatewayClient can
            // pick its hash-authenticated hosted-checkout verify vs its
            // Bearer-authenticated direct-channel one.
            $gatewayReference = $payment->gateway_transaction_id ?: $reference;
            // Payment routing (proposal, 2026-09-29) §7 — always the exact
            // gateway ROW this payment was started on (payment.gateway_id),
            // not just its provider name, since two rows can share one
            // provider with different credentials.
            // $prefetchedGatewayResult: reconcilePayment() already asked the
            // gateway to decide whether anything changed — reused, not re-fetched.
            $result = $prefetchedGatewayResult ?? $this->gateways->resolveForPayment($payment)->verifyTransaction($gatewayReference, $payment->method);
            // success | failed | pending (2026-10-10). A signed "transaction
            // failed" webhook makes a still-pending answer a definite failure.
            $outcome = $result['status'] === 'pending' && $gatewayReportedFailure ? 'failed' : $result['status'];
            $gatewayAmount = $result['amount'] ?? null;
            $gatewayCurrency = $result['currency'] ?? null;
            $gatewayBusinessRef = $result['businessRef'] ?? null;
            // The amount owed/paid is $payment->amount — locked in server-side
            // at initiate() and sent to Credo before the payer ever saw a
            // checkout page, so it's not something the payer could choose to
            // undercut. Credo's own reported settlement figure
            // (data.transAmount) isn't authoritative for that reason, and in
            // this sandbox it's actively misleading — Credo settles a fixed
            // small test amount regardless of what was requested. It's
            // preserved verbatim in gatewayResponse below for reconciliation,
            // just not treated as "the amount" here.
            $verifiedAmount = (float) $payment->amount;
            $rawGatewayResponse = $result['gatewayResponse'];
            $gatewayResponse = json_encode($rawGatewayResponse);
            // The gateway's own transaction id for this attempt — distinct
            // from $reference (our own merchant reference, which is what we
            // told the gateway to use, not what the gateway itself calls
            // the transaction). Recorded regardless of success/failure so a
            // failed attempt is still traceable against the gateway's own
            // records/support. Credo calls this `transRef`; FCMB calls it
            // `reference` (confirmed against mikro.gitbook.io/clnx's "Get
            // Transaction" response contract, 2026-09-16) — checking both
            // keys is safe since neither gateway's response shape uses the
            // other's key name for anything else. Bug fixed 2026-09-16:
            // this only ever checked `transRef`, so gateway_transaction_id
            // was silently always null for every FCMB payment.
            // A client that names its own transaction id ('transactionId', even
            // null) wins: TransactPay verifies by OUR order reference, so its
            // response must never overwrite gateway_transaction_id (2026-10-14).
            $gatewayTransactionId = array_key_exists('transactionId', $result)
                ? $result['transactionId']
                : ($result['gatewayResponse']['transRef'] ?? $result['gatewayResponse']['reference'] ?? null);
            // The gateway's own code and reason (2026-10-27), stored on the
            // payment so the payer sees why it failed or is still waiting.
            $gatewayCode = isset($result['code']) && $result['code'] !== '' ? mb_substr((string) $result['code'], 0, 50) : null;
            $gatewayMessage = isset($result['message']) && trim((string) $result['message']) !== '' ? mb_substr(trim((string) $result['message']), 0, 500) : null;
        } else {
            abort_unless($actor !== null && $actor->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'Only an admin can manually verify a non-gateway payment.');
            $outcome = ($clientPayload['status'] ?? null) === 'success' ? 'success' : 'failed';
            $gatewayAmount = $gatewayCurrency = $gatewayBusinessRef = null;
            $verifiedAmount = (float) ($clientPayload['amount'] ?? $payment->amount);
            $gatewayResponse = $clientPayload['gatewayResponse'] ?? null;
            $rawGatewayResponse = $gatewayResponse;
            $gatewayTransactionId = null;
            $gatewayCode = $gatewayMessage = null;
        }
        $gatewayAnswer = $gatewayCode !== null || $gatewayMessage !== null
            ? ['gateway_response_code' => $gatewayCode, 'gateway_response_message' => $gatewayMessage]
            : [];

        // Still in progress at the gateway: keep the payment as it is — never
        // FAILED on a maybe. The webhook or the reconcile job settles it.
        if ($outcome === 'pending') {
            Log::channel('payments')->info('Gateway reports the payment is still in progress', ['paymentId' => $payment->id, 'reference' => $reference, 'source' => $source]);
            // Written only when the answer changed (Eloquent skips a clean update).
            $payment->update($gatewayAnswer);
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'VERIFY_STILL_PENDING', 'source' => $source, 'reference_number' => $reference, 'gateway_transaction_id' => $payment->gateway_transaction_id, 'message' => $gatewayMessage, 'payload' => is_array($rawGatewayResponse) ? $rawGatewayResponse : null]);

            return $this->verifyResult($payment);
        }

        $succeeded = $outcome === 'success';
        $statusBefore = $payment->status;

        $result = DB::transaction(function () use ($payment, $reference, $source, $succeeded, $verifiedAmount, $gatewayResponse, $rawGatewayResponse, $gatewayTransactionId, $gatewayAmount, $gatewayCurrency, $gatewayBusinessRef, $gatewayAnswer, $gatewayMessage): array {
            /** @var Payment $payment */
            $payment = Payment::query()->with('invoice')->lockForUpdate()->findOrFail($payment->id);

            // A late failed callback/webhook must never downgrade a payment
            // that was completed by a retry or a concurrent successful check.
            if ($payment->status === 'COMPLETED') {
                PaymentGatewayLog::record([
                    'payment_id' => $payment->id,
                    'gateway' => $payment->gateway,
                    'event_type' => 'VERIFY_DUPLICATE_IGNORED',
                    'source' => $source,
                    'reference_number' => $reference,
                    'gateway_transaction_id' => $payment->gateway_transaction_id,
                    'message' => 'Payment was completed by a concurrent check between this call\'s gateway verify and the row lock below — a genuine race, not a plain retry.',
                ]);

                return $this->verifyResult($payment);
            }
            // Reuses the same $reference as the initiate-time PaymentTransaction
            // row (below) — legitimate; see 2026_08_27_000002_drop_unique_from_
            // payment_transactions_transaction_ref.php for why this column
            // can no longer be unique per row.
            PaymentTransaction::query()->create([
                'payment_id' => $payment->id,
                'transaction_ref' => $reference,
                'amount' => $verifiedAmount,
                'status' => $succeeded ? 'verified' : 'failed',
                'gateway_response' => $gatewayResponse,
                'processed_at' => now(),
                'created_at' => now(),
            ]);

            $invoice = $payment->invoice;
            $old = $payment->only(['status', 'amount']);

            if ($gatewayTransactionId !== null) {
                $payment->update(['gateway_transaction_id' => $gatewayTransactionId]);
            }

            // Strict checks (2026-10-10), skipped for test-mode payments (Credo's
            // sandbox settles a fixed amount): the gateway must have collected
            // at least the amount owed (more is allowed — the payer may bear
            // the processing fee), in naira, against OUR reference. A mismatch
            // is held for an admin, never counted as paid.
            $reviewReason = null;
            if ($succeeded && $payment->isGatewayMethod() && ! $payment->is_test_mode) {
                $reviewReason = match (true) {
                    $gatewayAmount !== null && $gatewayAmount + 0.01 < (float) $payment->amount => 'AMOUNT_MISMATCH',
                    $gatewayCurrency !== null && ! in_array($gatewayCurrency, ['NGN', '566'], true) => 'CURRENCY_MISMATCH',
                    $gatewayBusinessRef !== null && $gatewayBusinessRef !== $payment->reference_number => 'REFERENCE_MISMATCH',
                    default => null,
                };
            }
            if ($reviewReason !== null) {
                $payment->update(['status' => 'REVIEW', 'review_reason' => $reviewReason, 'verified_at' => now(), 'verified_via' => $source] + $gatewayAnswer);
                Log::channel('payments')->warning('Gateway payment held for review', ['paymentId' => $payment->id, 'reason' => $reviewReason, 'expectedAmount' => (float) $payment->amount, 'gatewayAmount' => $gatewayAmount, 'gatewayCurrency' => $gatewayCurrency, 'gatewayBusinessRef' => $gatewayBusinessRef]);
                PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'VERIFY_FLAGGED_FOR_REVIEW', 'source' => $source, 'reference_number' => $reference, 'gateway_transaction_id' => $gatewayTransactionId, 'message' => "{$reviewReason}: expected ₦{$payment->amount} NGN for {$payment->reference_number}; gateway reported " . ($gatewayAmount ?? '?') . ' ' . ($gatewayCurrency ?? '?') . ' for ' . ($gatewayBusinessRef ?? '?') . '.', 'payload' => is_array($rawGatewayResponse) ? $rawGatewayResponse : null]);
                $this->audit->log(['userId' => $invoice->user_id, 'action' => 'PAYMENT_VERIFY', 'entityType' => 'Payment', 'entityId' => $payment->id, 'oldValues' => $old, 'newValues' => ['status' => 'REVIEW', 'reviewReason' => $reviewReason]]);
                app(\App\Modules\Audit\Services\StaffAlertService::class)->alert(
                    "payment-review|{$payment->id}|{$reviewReason}",
                    "Payment held for review: {$payment->reference_number}",
                    "A payment was held instead of counted ({$reviewReason}): expected ₦" . number_format((float) $payment->amount, 2) . ' for ' . $payment->reference_number . '; the gateway reported ' . ($gatewayAmount !== null ? '₦' . number_format((float) $gatewayAmount, 2) : '?') . ' ' . ($gatewayCurrency ?? '') . ".\nInvoice {$invoice->invoice_number}. See Payment Checks.",
                    ['super_admin', 'bursary'],
                );

                return $this->verifyResult($payment->fresh());
            }

            if ($succeeded) {
                // Overpayment (2026-10-10): this money arrived on an invoice
                // that's already covered (e.g. a superseded attempt paid after
                // all). It still counts as received, but is flagged for refund.
                $alreadyPaid = $this->totalPaid($invoice);
                $overpaid = $alreadyPaid + (float) $payment->amount > (float) $invoice->amount + 0.01;
                $payment->update(array_merge(
                    ['status' => 'COMPLETED', 'verified_at' => now(), 'verified_via' => $source, 'paid_at' => now()] + $gatewayAnswer,
                    $overpaid ? ['refund_due' => true, 'review_reason' => 'OVERPAID'] : []
                ));
                if ($overpaid) {
                    Log::channel('payments')->warning('Overpayment detected — payment completed on an invoice that was already covered; refund due', ['paymentId' => $payment->id, 'invoiceId' => $invoice->id, 'invoiceAmount' => (float) $invoice->amount, 'paidBefore' => $alreadyPaid, 'thisPayment' => (float) $payment->amount]);
                    PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'OVERPAYMENT_DETECTED', 'source' => $source, 'reference_number' => $reference, 'message' => "Invoice {$invoice->id} (₦{$invoice->amount}) already had ₦{$alreadyPaid} paid; this ₦{$payment->amount} is flagged refund_due."]);
                }
                $this->recalculateInvoiceStatus($invoice);

                $freshInvoice = $invoice->fresh();
                Log::channel('payments')->info('Payment verified', ['paymentId' => $payment->id, 'invoiceId' => $invoice->id, 'invoiceStatus' => $freshInvoice->status, 'gatewayTransactionId' => $gatewayTransactionId]);
                PaymentGatewayLog::record([
                    'payment_id' => $payment->id,
                    'gateway' => $payment->gateway,
                    'event_type' => 'VERIFY_SUCCEEDED',
                    'source' => $source,
                    'reference_number' => $reference,
                    'gateway_transaction_id' => $gatewayTransactionId,
                    'message' => $gatewayMessage,
                    'payload' => is_array($rawGatewayResponse) ? $rawGatewayResponse : null,
                ]);

                try {
                    $this->notification->send([
                        'userId' => $invoice->user_id,
                        'channel' => 'IN_APP',
                        'subject' => 'Payment received',
                        'body' => "Your payment of ₦{$payment->amount} has been received. Invoice status: {$freshInvoice->status}.",
                    ], User::query()->findOrFail($invoice->user_id));
                } catch (Throwable $e) {
                    Log::warning('Notification failed for payment confirmation', ['paymentId' => $payment->id, 'error' => $e->getMessage()]);
                }

                if ($freshInvoice->status === 'PAID') {
                    $this->onInvoicePaid($freshInvoice);
                } elseif ($freshInvoice->status === 'PARTIALLY_PAID') {
                    // 2026-09-01: fires on ANY verified payment, no minimum
                    // — deliberately changed from a 50%-paid floor on
                    // explicit instruction ("even if it is in installments,
                    // his/her status should be changed completely").
                    // Generalized 2026-09-22 (§4.4/A31) — used to gate on
                    // isTuitionFeeInvoice() (a literal "Tuition Fee" name
                    // match), which could never fire for a major program
                    // whose terminal payment stage's FeeType happens to be
                    // named anything else. checkAdmissionCompletion() below
                    // determines on its own, from this applicant's actual
                    // resolved sequence, whether this partial payment is on
                    // their real terminal stage — see maybeCompleteAdmission()'s
                    // own docblock for the full reasoning. Idempotent either
                    // way, so a first tiny installment promotes and every
                    // later installment payment is a safe no-op here.
                    $this->checkAdmissionCompletion(User::query()->findOrFail($freshInvoice->user_id));
                }
            } else {
                $payment->update(['status' => 'FAILED'] + $gatewayAnswer);
                Log::warning('Payment verification failed', ['paymentId' => $payment->id, 'invoiceId' => $invoice->id, 'gatewayMessage' => $gatewayMessage]);
                PaymentGatewayLog::record([
                    'payment_id' => $payment->id,
                    'gateway' => $payment->gateway,
                    'event_type' => 'VERIFY_FAILED',
                    'source' => $source,
                    'reference_number' => $reference,
                    'gateway_transaction_id' => $gatewayTransactionId,
                    'message' => $gatewayMessage,
                    'payload' => is_array($rawGatewayResponse) ? $rawGatewayResponse : null,
                ]);
            }

            $this->audit->log([
                'userId' => $invoice->user_id,
                'action' => 'PAYMENT_VERIFY',
                'entityType' => 'Payment',
                'entityId' => $payment->id,
                'oldValues' => $old,
                'newValues' => ['status' => $payment->fresh()->status, 'amount' => (float) $payment->amount],
            ]);

            return $this->verifyResult($payment->fresh());
        });

        // Exam clearance (two-phase progression): a payment that just completed
        // can clear the student for exams — re-sync their Moodle exam group.
        // After the transaction, so the sync reads the committed amount_paid.
        if ($statusBefore !== 'COMPLETED' && Payment::query()->whereKey($payment->id)->value('status') === 'COMPLETED') {
            $this->notifyExamClearance((int) $payment->invoice_id);
        }

        return $result;
    }

    /**
     * Hands the invoice's student to the exam-clearance re-sync. The
     * dispatcher is a no-op unless the Moodle exam lock is on, never throws,
     * and defers its work past the response; the try/catch is the outer net
     * so nothing here can fail a payment.
     */
    private function notifyExamClearance(int $invoiceId): void
    {
        try {
            $invoice = Invoice::query()->find($invoiceId, ['id', 'user_id', 'student_id']);
            $studentId = $invoice?->student_id ?? ($invoice !== null ? \App\Models\User\Student::query()->where('user_id', $invoice->user_id)->value('id') : null);
            if ($studentId !== null) {
                app(\App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher::class)->afterPayment((int) $studentId);
            }
        } catch (Throwable $e) {
            Log::warning('Exam clearance re-sync could not be triggered after a payment', ['invoiceId' => $invoiceId, 'error' => $e->getMessage()]);
        }
    }

    /** The verify/status response shape (2026-10-10 adds reviewReason, refundDue, isTestMode). */
    private function verifyResult(Payment $payment): array
    {
        $payment->loadMissing('invoice');

        return [
            'paymentId' => $payment->id,
            'status' => $payment->status,
            'gatewayTransactionId' => $payment->gateway_transaction_id,
            'reviewReason' => $payment->review_reason,
            // 2026-10-27: the gateway's own answer, and what it means for the payer.
            'gatewayResponseCode' => $payment->gateway_response_code,
            'gatewayResponseMessage' => $payment->gateway_response_message,
            'outcomeMessage' => $payment->outcomeMessage(),
            'refundDue' => (bool) $payment->refund_due,
            'isTestMode' => (bool) $payment->is_test_mode,
            'invoice' => $this->invoiceVerifyShape($payment->invoice->fresh()),
        ];
    }

    /**
     * GET /fees/payments/{reference}/status (2026-10-10) — the stored status,
     * no gateway call, for the frontend to poll after the payer comes back.
     * The webhook / reconcile job keep it current.
     */
    public function paymentStatus(string $reference, User $actor): array
    {
        $payment = Payment::query()->with('invoice')->where('reference_number', $reference)->first();
        abort_if($payment === null, Response::HTTP_NOT_FOUND, 'Payment not found.');

        $actor->loadMissing('roles');
        abort_unless($actor->hasAnyRole(['admin', 'staff']) || $payment->invoice->user_id === $actor->id, Response::HTTP_FORBIDDEN, 'This payment does not belong to you.');

        return $this->verifyResult($payment);
    }

    /**
     * FCMB direct-card OTP challenge follow-up — authenticate-otp.md. The
     * OTP endpoint's own "SUCCESS"/"COMPLETE" claim is not trusted as
     * final on its own (same principle as everywhere else a gateway's
     * self-reported status is involved): once FCMB confirms the OTP, this
     * immediately re-verifies the transaction the normal, trusted way
     * (GET /pay/{reference} against FCMB itself) and only THEN marks the
     * Payment COMPLETED — so a payment can never be marked paid off the
     * OTP response alone.
     */
    public function authenticateOtp(string $reference, string $otp, ?User $actor): array
    {
        $gateway = $this->resolveMultiChannelGatewayForPayment($reference, $actor);
        $otpResult = $gateway->authenticateOtp($reference, $otp);

        if (($otpResult['action'] ?? null) === 'COMPLETE' || ($otpResult['status'] ?? null) === 'SUCCESS') {
            return array_merge($otpResult, $this->verifyPayment($reference, [], $actor));
        }

        return $otpResult;
    }

    /** FCMB direct-card "resend OTP" follow-up — authenticate-otp.md. */
    public function resendOtp(string $reference, ?User $actor): array
    {
        return $this->resolveMultiChannelGatewayForPayment($reference, $actor)->resendOtp($reference);
    }

    private function resolveMultiChannelGatewayForPayment(string $reference, ?User $actor): MultiChannelPaymentGatewayContract
    {
        /** @var Payment|null $payment */
        $payment = Payment::query()->where('reference_number', $reference)->with('invoice')->first();
        abort_if($payment === null, Response::HTTP_NOT_FOUND, 'Payment not found.');

        if ($actor !== null) {
            $actor->loadMissing('roles');
            abort_unless(
                $actor->hasAnyRole(['admin', 'staff']) || $payment->invoice->user_id === $actor->id,
                Response::HTTP_FORBIDDEN,
                'This payment does not belong to you.'
            );
        }

        $gateway = $this->gateways->resolveForPayment($payment);
        abort_unless($gateway instanceof MultiChannelPaymentGatewayContract, Response::HTTP_UNPROCESSABLE_ENTITY, 'This payment was not made through a gateway that supports OTP.');

        return $gateway;
    }

    private function invoiceVerifyShape(Invoice $invoice): array
    {
        // majorProgramId/majorProgramName added 2026-09-16 — the payer's
        // own dashboard (and any reconciliation) needs to know which
        // program a payment was actually for at a glance, not just the
        // fee category. Sourced from the invoice's own FeeType, which per
        // A12/A26 is now correctly resolved to the payer's real major
        // program (or null for a genuinely institution-wide fee, e.g. a
        // fee type that applies across every major program).
        $invoice->loadMissing('feeType.majorProgram');

        return [
            'id' => $invoice->id,
            'amountPaid' => (float) $invoice->amount_paid,
            'status' => $invoice->status,
            'feeType' => $invoice->feeType?->name,
            'majorProgramId' => $invoice->feeType?->major_program_id,
            'majorProgramName' => $invoice->feeType?->majorProgram?->name,
        ];
    }

    private function recalculateInvoiceStatus(Invoice $invoice): void
    {
        $totalPaid = $this->totalPaid($invoice);

        // A reversal can lower the total (2026-10-10): a PAID / PARTIALLY_PAID
        // invoice with nothing left paid goes back to PENDING.
        $status = match (true) {
            $totalPaid >= (float) $invoice->amount => 'PAID',
            $totalPaid > 0 => 'PARTIALLY_PAID',
            in_array($invoice->status, ['PAID', 'PARTIALLY_PAID'], true) => 'PENDING',
            default => $invoice->status,
        };

        $invoice->update(['amount_paid' => $totalPaid, 'status' => $status]);
    }

    /**
     * A gateway reported that a completed payment was reversed (Credo's
     * reverse webhook event, 2026-10-10). The gateway is asked first: only if
     * it no longer reports the transaction as successful is the payment
     * REVERSED and the invoice recalculated. If it still says successful, the
     * payment is held for REVIEW instead — never silently left as paid, never
     * reversed on the webhook's word alone. Side effects of the original
     * payment (admission progress, released results) are not undone
     * automatically; the admin sees the REVERSED/REVIEW status and decides.
     */
    public function reversePayment(Payment $payment, string $source = 'webhook'): array
    {
        if ($payment->status !== 'COMPLETED') {
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'REVERSAL_IGNORED', 'source' => $source, 'reference_number' => $payment->reference_number, 'message' => "Reversal reported for a {$payment->status} payment; nothing to reverse."]);

            return $this->verifyResult($payment);
        }

        $result = $this->gateways->resolveForPayment($payment)->verifyTransaction($payment->gateway_transaction_id ?: $payment->reference_number, $payment->method);

        return DB::transaction(function () use ($payment, $result, $source): array {
            $payment = Payment::query()->with('invoice')->lockForUpdate()->findOrFail($payment->id);
            $old = $payment->only(['status', 'refund_due']);

            if ($result['status'] === 'success') {
                $payment->update(['status' => 'REVIEW', 'review_reason' => 'REVERSAL_DISPUTED']);
                $event = 'REVERSAL_FLAGGED_FOR_REVIEW';
                $message = 'The gateway reported a reversal but still shows the transaction as successful; held for an admin.';
                app(\App\Modules\Audit\Services\StaffAlertService::class)->alert("payment-review|{$payment->id}|REVERSAL_DISPUTED", "Payment held for review: {$payment->reference_number}", "The gateway reported a reversal for {$payment->reference_number} but still shows it as successful. The payment is held for review. See Payment Checks.", ['super_admin', 'bursary']);
            } else {
                $payment->update(['status' => 'REVERSED', 'review_reason' => 'REVERSED_BY_GATEWAY', 'refund_due' => false]);
                $event = 'PAYMENT_REVERSED';
                $message = 'The gateway reversed this payment; the invoice was recalculated.';
            }
            $this->recalculateInvoiceStatus($payment->invoice);

            Log::channel('payments')->warning('Gateway reversal processed', ['paymentId' => $payment->id, 'result' => $payment->status, 'invoiceId' => $payment->invoice_id, 'invoiceStatus' => $payment->invoice->fresh()->status]);
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => $event, 'source' => $source, 'reference_number' => $payment->reference_number, 'gateway_transaction_id' => $payment->gateway_transaction_id, 'message' => $message, 'payload' => $result['gatewayResponse'] ?? null]);
            $this->audit->log(['userId' => $payment->invoice->user_id, 'action' => 'PAYMENT_REVERSE', 'entityType' => 'Payment', 'entityId' => $payment->id, 'oldValues' => $old, 'newValues' => ['status' => $payment->status]]);

            return $this->verifyResult($payment->fresh());
        });
    }

    /**
     * Acts on one stored Credo event and marks its inbox row PROCESSED.
     * Shared by the webhook and by the reconcile job's retry of FAILED events.
     * Throws (RuntimeException) when Credo can't be reached — caller decides.
     */
    public function processWebhookEvent(\App\Models\Payment\GatewayWebhookEvent $inbox, Payment $payment): array
    {
        $event = $inbox->event_type;
        $result = match (true) {
            str_contains($event, 'reverse') => $this->reversePayment($payment, 'webhook'),
            str_contains($event, 'fail') => $this->verifyPayment($payment->reference_number, [], null, 'webhook', gatewayReportedFailure: true),
            default => $this->verifyPayment($payment->reference_number, [], null, 'webhook'),
        };

        $inbox->update(['status' => 'PROCESSED', 'processed_at' => now(), 'payment_id' => $payment->id, 'attempts' => $inbox->attempts + 1, 'last_error' => null]);

        return $result;
    }

    /**
     * Reconcile job (2026-10-10): an attempt whose link expired more than a
     * day ago and that the gateway still calls "in progress" was abandoned —
     * it becomes FAILED (EXPIRED). A late success can still revive it:
     * verifyPayment() completes FAILED attempts too.
     */
    /**
     * The reconcile job's per-payment step (2026-10-13): ask the gateway for
     * the payment's true status, compare it with ours, and write ONLY when
     * they differ — a run that finds nothing new writes nothing, so running it
     * any number of times gives the same table (idempotent).
     *
     * Gateway → our status:
     *  - success → COMPLETED. A PENDING/FAILED/SUPERSEDED payment is completed
     *    through verifyPayment() (row lock, amount/currency/reference checks,
     *    overpayment flag, invoice, admission).
     *  - failed  → FAILED, for a PENDING payment only.
     *  - pending → no change (never FAILED on a maybe); an attempt abandoned
     *    over a day ago is expired once.
     * A COMPLETED payment the gateway now calls failed is NOT downgraded
     * automatically (taking away a paid status needs a human, and a reversal
     * arrives as its own signed event): it's recorded once as
     * RECONCILE_DISCREPANCY for an admin. REVIEW/REVERSED/REFUNDED are
     * admin-owned and skipped.
     *
     * @return array{result: 'changed'|'unchanged'|'discrepancy'|'skipped', from: string, to: string, gateway: ?string}
     */
    public function reconcilePayment(Payment $payment): array
    {
        $before = $payment->status;
        if (! $payment->isGatewayMethod() || in_array($before, ['REVIEW', 'REVERSED', 'REFUNDED'], true)) {
            return ['result' => 'skipped', 'from' => $before, 'to' => $before, 'gateway' => null];
        }

        $reference = $payment->gateway_transaction_id ?: $payment->reference_number;
        $gatewayResult = $this->gateways->resolveForPayment($payment)->verifyTransaction($reference, $payment->method);
        $gatewayStatus = $gatewayResult['status'];

        // An explicit reversal (TransactPay statusId 6, from an authenticated
        // verify call — not an unsigned webhook): a paid payment is reversed
        // once (REVERSED is then admin-owned and skipped); anything else that
        // was never paid is simply a failure.
        if ($gatewayStatus === 'reversed') {
            if ($before === 'COMPLETED') {
                $after = $this->reversePayment($payment, 'system')['status'];

                return ['result' => $after === $before ? 'unchanged' : 'changed', 'from' => $before, 'to' => $after, 'gateway' => $gatewayStatus];
            }
            $gatewayStatus = 'failed';
            $gatewayResult['status'] = 'failed';
        }

        if ($before === 'COMPLETED' && $gatewayStatus === 'failed') {
            $alreadyRecorded = PaymentGatewayLog::query()->where('payment_id', $payment->id)->where('event_type', 'RECONCILE_DISCREPANCY')->exists();
            if (! $alreadyRecorded) {
                Log::channel('payments')->warning('Reconcile: a COMPLETED payment is reported failed by the gateway', ['paymentId' => $payment->id, 'reference' => $payment->reference_number]);
                PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'RECONCILE_DISCREPANCY', 'source' => 'system', 'reference_number' => $payment->reference_number, 'gateway_transaction_id' => $payment->gateway_transaction_id, 'message' => 'Marked COMPLETED here, but the gateway now reports it failed. Not changed automatically; an admin should check it against the gateway dashboard.', 'payload' => $gatewayResult['gatewayResponse'] ?? null]);
            }

            return ['result' => 'discrepancy', 'from' => $before, 'to' => $before, 'gateway' => $gatewayStatus];
        }

        $differs = match ($gatewayStatus) {
            'success' => $before !== 'COMPLETED',
            'failed' => $before === 'PENDING',
            default => false,
        };

        if (! $differs) {
            if ($gatewayStatus === 'pending' && $before === 'PENDING') {
                $this->expireAbandonedAttempt($payment);
                $after = $payment->fresh()->status;
                if ($after !== $before) {
                    return ['result' => 'changed', 'from' => $before, 'to' => $after, 'gateway' => $gatewayStatus];
                }
            }

            return ['result' => 'unchanged', 'from' => $before, 'to' => $before, 'gateway' => $gatewayStatus];
        }

        $after = $this->verifyPayment($payment->reference_number, [], null, 'system', false, $gatewayResult)['status'];

        return ['result' => $after === $before ? 'unchanged' : 'changed', 'from' => $before, 'to' => $after, 'gateway' => $gatewayStatus];
    }

    public function expireAbandonedAttempt(Payment $payment): void
    {
        if ($payment->status !== 'PENDING' || $payment->expires_at === null || $payment->expires_at->isAfter(now()->subDay())) {
            return;
        }

        $payment->update(['status' => 'FAILED', 'review_reason' => 'EXPIRED']);
        Log::channel('payments')->info('Abandoned payment attempt expired', ['paymentId' => $payment->id, 'reference' => $payment->reference_number]);
        PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => $payment->gateway, 'event_type' => 'PAYMENT_EXPIRED', 'source' => 'system', 'reference_number' => $payment->reference_number, 'message' => 'Checkout link expired over a day ago and the gateway still reports it in progress; marked FAILED (EXPIRED).']);
    }

    private function totalPaid(Invoice $invoice): float
    {
        return (float) Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'COMPLETED')
            ->sum('amount');
    }

    /**
     * fee_workflow.md /onInvoicePaid — post-payment hooks. The
     * Acceptance-specific side effect stays name-matched (a distinct,
     * narrower rule about auto-accepting a still-OFFERED admission offer —
     * not part of the §4.4 generalization below); the applicant->student
     * completion check runs for every paid invoice regardless of the
     * FeeType's name, per checkAdmissionCompletion()'s own docblock.
     */
    private function onInvoicePaid(Invoice $invoice): void
    {
        $feeType = $invoice->feeType()->first(['name', 'category']);
        /** @var User $user */
        $user = User::query()->findOrFail($invoice->user_id);

        // By category too (2026-10-29): a major program's own acceptance fee
        // can be named anything.
        if ($feeType?->name === self::ACCEPTANCE_FEE || $feeType?->category === 'ACCEPTANCE') {
            $this->onAcceptanceFeePaid($user, $invoice);
        }

        $this->checkAdmissionCompletion($user);
        $this->releaseWithheldResults($invoice);

        // 2026-12-05: a paid registration fee registers the compulsory courses (never throws).
        app(\App\Modules\Enrollment\Services\RegistrationFeeService::class)->onInvoiceSettled($invoice);
    }

    /**
     * Backend brief item 7 (2026-09-28): a result withheld for outstanding
     * fees used to stay withheld after the student paid, until an admin
     * happened to re-run publish. Runs the same release PublishService's
     * publish() itself performs, scoped to this one student, right after
     * their invoice clears (paid or waived) — never blocks the payment
     * flow if it fails.
     */
    private function releaseWithheldResults(Invoice $invoice): void
    {
        if ($invoice->student_id === null) {
            return;
        }

        try {
            $this->resultPublisher->releaseForStudent((int) $invoice->student_id);
        } catch (Throwable $e) {
            Log::warning('Releasing withheld results after fee clearance failed', ['invoiceId' => $invoice->id, 'studentId' => $invoice->student_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Real incident 2026-09-04 (users 5, 11, 14 all hit this): the ONLY
     * thing that ever flips Admission.status to ACCEPTED is
     * AdmissionOfferService::accept() - but POST /fees/acceptance/initiate
     * (initiateForFeeType(), this class's own "purpose-built wrapper for
     * the admission payment journey") creates/reuses the exact same
     * Acceptance Fee invoice independently, with no requirement that
     * accept() was ever called first. A student who pays via that path
     * gets a real, verified Acceptance Fee payment while their Admission
     * silently stays OFFERED forever - which then blocks
     * StudentCreationService::createFromAdmission()'s findAcceptedAdmission()
     * guard on the later tuition payment, even though everything else
     * about their payment history looks completely normal.
     *
     * Paying the Acceptance Fee IS the applicant's acceptance in practice,
     * regardless of which of the two endpoints they went through - so this
     * closes the gap the same way onTuitionPaymentVerified() already does
     * for the applicant->student transition: treat the payment itself as
     * authoritative rather than requiring a second, separate action that
     * evidently doesn't always happen. Only touches an admission still
     * OFFERED, so calling accept() first (the normal path) is unaffected.
     */
    private function onAcceptanceFeePaid(User $user, Invoice $invoice): void
    {
        $admission = Admission::query()
            ->whereHas('application', fn($q) => $q->where('user_id', $user->id))
            ->where('status', 'OFFERED')
            ->latest('id')
            ->first();

        if ($admission !== null) {
            $admission->update(['status' => 'ACCEPTED']);
            Log::info('Admission auto-accepted on acceptance-fee payment', ['userId' => $user->id, 'admissionId' => $admission->id]);
        }

        $this->createTuitionInvoice($user, $invoice->issued_by);
    }

    /**
     * Replaces the old onTuitionPaymentVerified() (removed 2026-09-22,
     * §4.4/A31) — that method only ever fired for an invoice whose FeeType
     * was literally named "Tuition Fee", which structurally could never
     * promote an applicant on a major program whose terminal payment
     * stage's fee happens to be named anything else, and (more
     * fundamentally) had no way to express "this sequence has no DECISION
     * stage at all, completion doesn't wait on one" — exactly the bug that
     * left a real Certificate applicant (Adaeze Eze) permanently stuck as
     * "Applicant" despite paying in full. Delegates entirely to
     * AdmissionStageProgressService::maybeCompleteAdmission() — resolved
     * lazily via the container rather than constructor-injected, since
     * that service already depends on this one (for initiatePayment()); a
     * constructor cycle would otherwise result. See that method's own
     * docblock for the full two-trigger reasoning (sequence reached
     * COMPLETE, or a partial payment on this applicant's own terminal
     * stage). Never lets a failure here take the payment down with it —
     * this runs inside verifyPayment()'s DB::transaction(), so an
     * uncaught exception would roll back the PAYMENT completion too, not
     * just the admission-completion side effect (real incident 2026-09-01,
     * same reasoning this always had).
     */
    private function checkAdmissionCompletion(User $user): void
    {
        try {
            app(\App\Modules\Admission\Services\AdmissionStageProgressService::class)->maybeCompleteAdmission($user);
        } catch (Throwable $e) {
            Log::warning('Admission completion check failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Double-payment guard (2026-10-10): re-checks, with the gateway, every
     * attempt on this invoice that might still be paid — the open one(s), and
     * any superseded in the last 24h — before a new attempt can start. A
     * failed check is logged and skipped; the attempt keeps its status and
     * the reconcile job picks it up.
     */
    private function settleOpenAttempts(Invoice $invoice): void
    {
        $candidates = Payment::query()
            ->where('invoice_id', $invoice->id)
            ->whereIn('method', Payment::GATEWAY_METHODS)
            ->where(fn ($q) => $q->where('status', 'PENDING')
                ->orWhere(fn ($q2) => $q2->where('status', 'SUPERSEDED')->where('updated_at', '>', now()->subDay())))
            ->orderByDesc('id')->limit(5)->get();

        foreach ($candidates as $attempt) {
            try {
                $this->verifyPayment($attempt->reference_number, [], null, 'initiate');
            } catch (Throwable $e) {
                Log::channel('payments')->warning('Could not re-check an open attempt before starting a new one', ['paymentId' => $attempt->id, 'reference' => $attempt->reference_number, 'error' => $e->getMessage()]);
                PaymentGatewayLog::record(['payment_id' => $attempt->id, 'gateway' => $attempt->gateway, 'event_type' => 'VERIFY_ON_RETRY_FAILED', 'source' => 'initiate', 'reference_number' => $attempt->reference_number, 'message' => mb_substr($e->getMessage(), 0, 500)]);
            }
        }
    }

    /** The initiate response when the invoice turns out to be paid already — no new attempt, no new link. */
    private function alreadyPaidResult(Invoice $invoice): array
    {
        $paid = Payment::query()->where('invoice_id', $invoice->id)->where('status', 'COMPLETED')->orderByDesc('id')->first();

        Log::channel('payments')->info('Initiate answered "already paid" — no new attempt started', ['invoiceId' => $invoice->id, 'paymentId' => $paid?->id]);
        PaymentGatewayLog::record(['payment_id' => $paid?->id, 'gateway' => $paid?->gateway, 'event_type' => 'PAYMENT_ALREADY_PAID', 'source' => 'initiate', 'reference_number' => $paid?->reference_number, 'message' => "Invoice {$invoice->id} is already PAID; the payer was told so instead of being charged again."]);

        return [
            'paymentId' => $paid?->id,
            'referenceNumber' => $paid?->reference_number,
            'checkoutUrl' => null,
            'virtualAccount' => null,
            'bankAccount' => null,
            'otpRequired' => false,
            'authUrl' => null,
            'status' => 'COMPLETED',
            'gateway' => $paid?->gateway,
            'alreadyPaid' => true,
            'reused' => false,
            'expiresAt' => null,
        ];
    }

    /** The initiate response for an existing open attempt handed back on a retry. */
    private function attemptResult(Payment $payment, bool $reused): array
    {
        return [
            'paymentId' => $payment->id,
            'referenceNumber' => $payment->reference_number,
            'checkoutUrl' => $payment->checkout_url,
            'virtualAccount' => null,
            'bankAccount' => null,
            'otpRequired' => false,
            'authUrl' => null,
            'status' => $payment->status,
            'gateway' => $payment->gateway,
            'alreadyPaid' => false,
            'reused' => $reused,
            'expiresAt' => $payment->expires_at?->toISOString(),
        ];
    }

    private function generateReferenceNumber(): string
    {
        $prefix = 'PAY-' . now()->year . '-';

        $last = Payment::query()
            ->where('reference_number', 'like', $prefix . '%')
            ->orderByDesc('reference_number')
            ->value('reference_number');

        // (int) cast on the substr stops at the first non-digit character,
        // so the random suffix appended below never breaks this parse -
        // "000001-A3F9C2" still casts to 1, same as it always has.
        $nextSeq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        // FCMB's hosted checkout requires invoiceRequestReference to be
        // 20-60 characters (confirmed against its real API 2026-09-10) -
        // the plain "PAY-2026-000001" format (15 chars) was rejected
        // outright. A random suffix clears that minimum comfortably
        // without changing the sequential-numbering scheme Credo already
        // relies on, or the fixed-width digit padding orderByDesc() above
        // depends on to find the true highest sequence.
        return $prefix . str_pad((string) $nextSeq, 6, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(6));
    }

    /**
     * The page to send the payer back to once the payment is settled —
     * recorded on the Payment itself (return_url) at initiate time, since
     * Credo's own callbackUrl now always points at our backend
     * (PaymentController::callback(), which does the real verification and
     * then 302s here). A caller-supplied callbackUrl is honored as-is —
     * normally the exact dashboard page the user started paying from —
     * falling back to this portal's own /verify-payments landing page only
     * when the caller doesn't send one.
     */
    private function resolveReturnUrl(?string $callbackUrl): string
    {
        $fallback = rtrim(config('app.frontend_url'), '/') . '/verify-payments';
        if (empty($callbackUrl)) {
            return $fallback;
        }

        // Open-redirect guard (2026-11-16): the payer's browser is sent to
        // this address after paying, with the reference and status on it, so
        // only this portal's own frontend (or a host listed in
        // PAYMENTS_ALLOWED_RETURN_HOSTS) is accepted. Anything else - another
        // site, javascript:, a protocol-relative //evil.example - falls back
        // to the portal's own page and is logged.
        if (self::isAllowedReturnUrl($callbackUrl)) {
            return $callbackUrl;
        }
        Log::channel('payments')->warning('Payment return URL rejected (not this portal)', ['callbackUrl' => mb_substr($callbackUrl, 0, 300)]);

        return $fallback;
    }

    public static function isAllowedReturnUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) || empty($parts['host'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        $allowed = array_filter(array_map(fn ($h) => strtolower(trim($h)), array_merge(
            [(string) parse_url((string) config('app.frontend_url'), PHP_URL_HOST)],
            (array) config('payments.allowed_return_hosts', [])
        )));
        if (strtolower($parts['scheme']) === 'http' && ! in_array($host, ['localhost', '127.0.0.1'], true) && app()->environment('production')) {
            return false;
        }

        return in_array($host, $allowed, true);
    }
}
