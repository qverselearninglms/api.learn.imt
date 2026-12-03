<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Configuration\Setting;
use App\Models\Payment\GatewayWebhookEvent;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGatewayLog;
use App\Modules\Fee\Controllers\Concerns\AuthorizesFee;
use App\Modules\Fee\Requests\InitiatePaymentRequest;
use App\Modules\Fee\Requests\UpdateActiveGatewayRequest;
use App\Modules\Fee\Requests\VerifyPaymentRequest;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class PaymentController extends Controller
{
    use AuthorizesFee;
    use ScopesByMajorProgram;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentGatewayResolver $gateways,
        private readonly \App\Modules\Audit\Services\AuditService $audit,
        private readonly \App\Modules\Fee\Services\GatewayAssignmentService $gatewayAssignments,
    ) {
    }

    /**
     * GET /fees/gateway — any authenticated staff/admin can see which
     * gateway is active.
     *
     * Payment routing (proposal, 2026-09-29) — once migrated (payment_
     * gateways exists), this is a thin compatibility shim over the new
     * system's institution DEFAULT assignment, reporting that resolved
     * gateway's provider name instead of the old global Setting (which
     * nothing updates any more once migrated — see initiatePayment()'s
     * own routingMigrated guard). Before migration, unchanged.
     */
    public function activeGateway(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        if (\Illuminate\Support\Facades\Schema::hasTable('payment_gateways')) {
            $default = $this->gatewayAssignments->effectiveGateway(null);

            return response()->json(['data' => ['activeGateway' => $default?->provider]]);
        }

        return response()->json(['data' => ['activeGateway' => $this->gateways->activeGatewayName()]]);
    }

    /**
     * PATCH /fees/gateway — super-admin only. Switches which gateway
     * handles every NEW payment initiated from this moment on; payments
     * already in flight keep verifying against whichever gateway they
     * actually started on (PaymentService reads Payment.gateway, not this
     * setting, for verification).
     *
     * Payment routing (proposal, 2026-09-29) — once migrated, this sets
     * the new system's institution DEFAULT assignment instead of the old
     * Setting (GatewayAssignmentService::setDefault(), full history +
     * audit trail, same as the real PUT /payments/gateway-assignments/
     * default). Can only disambiguate when exactly one enabled gateway
     * row exists for the given provider name — see the 409 below. Use the
     * real endpoint directly once more than one row per provider exists
     * (e.g. a TEST and a LIVE Credo row). Before migration, unchanged
     * (writes the old Setting, as it always did).
     */
    public function updateActiveGateway(UpdateActiveGatewayRequest $request): JsonResponse
    {
        $admin = $this->requireSuperAdmin($request);
        $gatewayName = $request->validated('gateway');
        $reason = $request->validated('reason') ?? "Switched via legacy /fees/gateway endpoint";

        if (\Illuminate\Support\Facades\Schema::hasTable('payment_gateways')) {
            $candidates = \App\Models\Payment\PaymentGateway::query()->where('provider', $gatewayName)->where('is_enabled', true)->get();
            abort_if($candidates->count() !== 1, Response::HTTP_CONFLICT, $candidates->isEmpty()
                ? "No enabled \"{$gatewayName}\" gateway exists — create one via POST /payments/gateways first."
                : "More than one enabled \"{$gatewayName}\" gateway exists — use PUT /payments/gateway-assignments/default with a specific gatewayId instead.");

            $this->gatewayAssignments->setDefault($candidates->first()->id, $reason, $admin);

            return response()->json(['data' => ['activeGateway' => $gatewayName]]);
        }

        $previousGateway = $this->gateways->activeGatewayName();

        $setting = Setting::query()->updateOrCreate(
            ['group' => 'payments', 'key' => 'active_gateway'],
            ['value' => $gatewayName]
        );

        // B30 item 1 (2026-09-29 bruno re-audit) — a gateway switch wrote no
        // history at all, so it wasn't auditable. Logged here the same way
        // every other admin-facing change in this codebase is; a dedicated
        // gateway-assignment-history table is part of the not-yet-built
        // payment-routing proposal (sandbox/payment-routing) — this is the
        // minimal fix with today's infrastructure, not a substitute for it.
        if ($previousGateway !== $gatewayName) {
            $this->audit->log([
                'userId' => $admin->id,
                'action' => 'UPDATE',
                'entityType' => 'Setting',
                'entityId' => $setting->id,
                'oldValues' => ['activeGateway' => $previousGateway],
                'newValues' => ['activeGateway' => $gatewayName, 'reason' => $reason],
            ]);
        }

        Log::info('Active payment gateway switched', ['gateway' => $gatewayName, 'previousGateway' => $previousGateway, 'reason' => $reason, 'adminId' => $admin->id]);

        return response()->json(['data' => ['activeGateway' => $setting->value]]);
    }

    public function initiate(InitiatePaymentRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        try {
            $result = $this->payments->initiatePayment($user, $request->validated());
        } catch (RuntimeException $e) {
            return $this->gatewayErrorResponse($e, $user->id);
        }

        return response()->json($result, Response::HTTP_CREATED);
    }

    public function initiateApplication(Request $request): JsonResponse
    {
        return $this->initiateForFeeType($request, PaymentService::APPLICATION_FEE);
    }

    public function initiateAcceptance(Request $request): JsonResponse
    {
        return $this->initiateForFeeType($request, PaymentService::ACCEPTANCE_FEE);
    }

    public function initiateTuition(Request $request): JsonResponse
    {
        return $this->initiateForFeeType($request, PaymentService::TUITION_FEE);
    }

    /**
     * Purpose-built wrappers for the admission payment journey (Student
     * Admission Progress spec §4) — not in fee_README.md's generic table,
     * flagged here and in PROJECT_TRACKER.md same as other deliberate
     * spec additions in this codebase (e.g. Auth's POST /auth/users).
     *
     * §4a: an optional `amount` in the body is passed straight through to
     * PaymentService::initiateForFeeType() — meaningful for Tuition (which
     * supports installments), a no-op default (full balance) for
     * Application/Acceptance if nobody sends it, and rejected by that
     * service's own allow_installments check if someone sends a partial
     * amount against a fee type that doesn't support it.
     */
    private function initiateForFeeType(Request $request, string $feeTypeName): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $method = $request->input('method', 'GATEWAY');
        abort_unless(in_array($method, ['BANK_TRANSFER', 'CARD', 'USSD', 'GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD'], true), Response::HTTP_UNPROCESSABLE_ENTITY, 'Invalid payment method.');

        if ($method === 'GATEWAY_CARD') {
            $request->validate([
                'cardData' => ['required', 'array'],
                'cardData.pan' => ['required', 'string', 'digits_between:13,19'],
                'cardData.cvv' => ['required', 'string', 'digits_between:3,4'],
                'cardData.expiryDate' => ['required', 'string', 'regex:/^\d{2}\/\d{2}$/'],
                'cardData.pin' => ['required', 'string', 'digits:4'],
            ]);
        }

        $amount = $request->filled('amount') ? (float) $request->input('amount') : null;

        try {
            $result = $this->payments->initiateForFeeType(
                $user,
                $feeTypeName,
                $method,
                $request->input('callbackUrl'),
                $amount,
                $request->input('cardData'),
                $request->input('redirectUrl'),
            );
        } catch (RuntimeException $e) {
            return $this->gatewayErrorResponse($e, $user->id);
        }

        return response()->json([
            'success' => true,
            'reference' => $result['referenceNumber'],
            'gateway_url' => $result['checkoutUrl'],
            'virtualAccount' => $result['virtualAccount'],
            'otpRequired' => $result['otpRequired'],
            'authUrl' => $result['authUrl'],
            // 2026-10-10: alreadyPaid → the invoice was paid (no new charge
            // started); reused → the still-open attempt's link was returned.
            'status' => $result['status'],
            'alreadyPaid' => $result['alreadyPaid'] ?? false,
            'reused' => $result['reused'] ?? false,
            'expiresAt' => $result['expiresAt'] ?? null,
        ], Response::HTTP_CREATED);
    }

    /** GET /fees/payments/{reference}/status — stored status, no gateway call (2026-10-10). */
    public function status(Request $request, string $reference): JsonResponse
    {
        return response()->json($this->payments->paymentStatus($reference, $this->authenticatedUser($request)));
    }

    /**
     * Both gateway clients (CredoGatewayClient, FcmbGatewayClient) only
     * ever throw a bare RuntimeException (never an HttpException) — for
     * missing configuration and for non-2xx/error responses from the
     * gateway itself. Surfacing that as a clean 502 here (instead of
     * letting it fall through to Laravel's generic 500 handler) means a
     * misconfigured or unreachable gateway shows up as a readable API
     * error rather than a bare "Server Error" with no detail in
     * production (APP_DEBUG is off there).
     *
     * Bug fixed 2026-09-16 (found while fixing the admission-stage
     * payment route's own copy of this same pattern, A26 follow-up):
     * every catch (RuntimeException $e) above this method also catches
     * Symfony's HttpException — what abort_if/abort_unless/abort() throw
     * — since it itself extends \RuntimeException. That silently
     * relabeled every genuine validation error already thrown inside
     * PaymentService::initiatePayment() and friends (wrong amount, wrong
     * invoice status, not the invoice owner, …) as a 502 "Payment gateway
     * error" instead of its real 4xx status and message — confirmed live:
     * a wrong-amount PATCH that should 422 with "amount must equal the
     * full outstanding balance" was instead surfacing as a 502. Real
     * HttpExceptions now pass through unchanged; only a genuine gateway
     * RuntimeException reaches the 502 below.
     */
    private function gatewayErrorResponse(RuntimeException $e, int $userId): JsonResponse
    {
        if ($e instanceof HttpExceptionInterface) {
            throw $e;
        }

        Log::error('Payment gateway initiation failed', ['error' => $e->getMessage(), 'userId' => $userId]);

        return response()->json([
            'message' => 'Payment gateway error: ' . $e->getMessage(),
        ], Response::HTTP_BAD_GATEWAY);
    }

    /**
     * Callable by the payment's own owner (self-serve, after a gateway
     * redirect) as well as admin/staff — see PaymentService::verifyPayment()'s
     * docblock for why this is still safe (the client's own claim is never
     * trusted for the GATEWAY path).
     */
    public function verify(VerifyPaymentRequest $request, string $reference): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        // Bug fixed 2026-09-16, confirmed live: this had no try/catch at
        // all, unlike every other route in this controller that calls
        // into a gateway client — a real gateway RuntimeException
        // (confirmed live re-verifying an abandoned FCMB reference)
        // crashed with a bare, uninformative 500 instead of the same
        // clean 502 the rest of this controller already returns.
        try {
            $result = $this->payments->verifyPayment($reference, $request->validated(), $user, 'manual');
        } catch (RuntimeException $e) {
            return $this->gatewayErrorResponse($e, $user->id);
        }

        return response()->json($result);
    }

    /** POST /fees/payments/{reference}/otp/authenticate — FCMB direct-card OTP challenge follow-up. */
    public function authenticateOtp(Request $request, string $reference): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $request->validate(['otp' => ['required', 'string']]);

        try {
            $result = $this->payments->authenticateOtp($reference, $request->input('otp'), $user);
        } catch (RuntimeException $e) {
            return $this->gatewayErrorResponse($e, $user->id);
        }

        return response()->json($result);
    }

    /** POST /fees/payments/{reference}/otp/resend — FCMB direct-card "resend OTP". */
    public function resendOtp(Request $request, string $reference): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        try {
            $result = $this->payments->resendOtp($reference, $user);
        } catch (RuntimeException $e) {
            return $this->gatewayErrorResponse($e, $user->id);
        }

        return response()->json($result);
    }

    /**
     * Public — the browser leg of a GATEWAY checkout. Credo redirects the
     * payer here (the callbackUrl we hand it at initiate time is always
     * this endpoint, never a frontend URL directly) with the reference as
     * a route param and its own status query params appended; those query
     * params are informational only — the transaction is always
     * re-verified against Credo itself via PaymentService::verifyPayment(),
     * same trusted server-to-server check the webhook uses ($actor = null
     * skips the ownership check for the same reason). Idempotent if the
     * webhook already completed verification first. Ends by forwarding the
     * browser to the Payment's own return_url (the page the caller was
     * actually on when they started paying — see
     * PaymentService::resolveReturnUrl()), with status/reference/feeType
     * appended so that page can render the outcome without another lookup
     * or having to infer the fee type from the raw amount (unreliable —
     * Credo's sandbox settles a fixed small test amount regardless of what
     * was actually requested, so amount-based guessing breaks there even
     * though it might coincidentally work in production).
     */
    public function callback(Request $request, string $reference): RedirectResponse
    {
        $payment = Payment::query()->where('reference_number', $reference)->first();
        $fallbackUrl = rtrim((string) config('app.frontend_url'), '/') . '/verify-payments';
        $returnUrl = $payment?->return_url ?: $fallbackUrl;
        // Checked again here, so an address stored before the guard (or an
        // allow-list change) can't send the payer off-site (2026-11-16).
        if (! \App\Modules\Fee\Services\PaymentService::isAllowedReturnUrl($returnUrl)) {
            $returnUrl = $fallbackUrl;
        }

        try {
            $result = $this->payments->verifyPayment($reference, [], null, 'redirect');
            // Only a definite gateway failure is "failed" (2026-10-27): a live
            // card payment is often still processing when the payer lands
            // back here, and calling that "failed" told a charged payer their
            // payment didn't go through. Anything else (PENDING, REVIEW) gets
            // "pending", so the page runs its own verify and shows the truth.
            $status = match ($result['status']) {
                'COMPLETED' => 'success',
                'FAILED', 'SUPERSEDED' => 'failed',
                default => 'pending',
            };
            $feeType = $result['invoice']['feeType'] ?? null;
        } catch (Throwable $e) {
            // The gateway couldn't be asked (outage, timeout): unknown, not failed.
            Log::warning('Payment callback verification failed', ['reference' => $reference, 'error' => $e->getMessage()]);
            $status = 'pending';
            $feeType = null;
        }

        $separator = str_contains($returnUrl, '?') ? '&' : '?';

        return redirect()->away($returnUrl . $separator . http_build_query(array_filter([
            'reference' => $reference,
            'status' => $status,
            'feeType' => $feeType,
        ])));
    }

    /**
     * fee_workflow.md §6 — public, signature-verified. No Credo webhook
     * signature secret is configured in this environment; every payload is
     * rejected until one is (never process an unverified payload).
     *
     * CONFIRMED 2026-08-27 against Credo's own docs (docs.credocentral.com/
     * docs/go-live-checklist, guides/webhooks/overview) — the originally-
     * guessed scheme (HMAC-SHA512 of the raw payload, keyed by a dedicated
     * "webhook secret") is not how Credo signs webhooks. The real formula
     * is SHA512(Token + businessCode) — but "Token" here is a merchant-
     * chosen secret specified at webhook setup time on Credo's own
     * dashboard, NOT the API secret_key used for initialize/verify calls
     * (an initial guess this session also got wrong, corrected once the
     * actual dashboard fields were checked). Settings group "credo"
     * therefore needs credo_webhook_token (the value your teammate chose
     * when creating the webhook) and credo_business_code (from the Credo
     * dashboard's Settings module — every real transaction response this
     * session has also echoed it back as data.businessCode).
     */
    public function webhook(Request $request): JsonResponse
    {
        // Explicit, greppable log line added 2026-09-17 — before this,
        // there was no unambiguous way to confirm from the logs alone that
        // a real webhook call ever reached this endpoint at all (as
        // opposed to a payment only ever getting verified via the
        // frontend's own post-redirect manual verify() call, which hits
        // PaymentService::verifyPayment() through a completely different
        // route and logs an identical "Payment verified" line with no
        // channel marker). Search logs for "Webhook received" to confirm
        // the gateway is actually calling this URL at all, independent of
        // whether the signature check that follows then accepts it.
        Log::channel('payments')->info('Webhook received', [
            'ip' => $request->ip(),
            'hasCredoSignature' => $request->hasHeader('X-Credo-Signature') || $request->hasHeader('credo-signature'),
            'hasFcmbHash' => $request->filled('hash') && $request->filled('invoiceRequestReference'),
            'event' => $request->input('event'),
            'payloadKeys' => array_keys($request->all()),
        ]);

        // Durable, queryable twin of the log line above — added 2026-09-22
        // so "did a webhook ever arrive at all" is answerable from the
        // payment_gateway_logs table rather than only from a log-file
        // grep. payment_id isn't resolved yet at this point (that happens
        // inside each gateway-specific handler below); this row is what
        // still proves the call happened even for a rejected-signature or
        // unrecognized payload that never gets that far. This endpoint's
        // payload shape is always gateway transaction fields, never raw
        // card details, so storing it verbatim here is safe.
        PaymentGatewayLog::record([
            'event_type' => 'WEBHOOK_RECEIVED',
            'source' => 'webhook',
            'reference_number' => $request->input('invoiceRequestReference') ?? $request->input('data.reference') ?? $request->input('reference'),
            'ip_address' => $request->ip(),
            'payload' => $request->all(),
        ]);

        // Both gateways share this one URL (FCMB's dashboard was configured
        // with the exact same webhook endpoint Credo already uses), so
        // which one actually sent this has to be told apart from the
        // request itself - Credo signs via a dedicated header, FCMB signs
        // via a `hash` field inside the JSON body alongside
        // invoiceRequestReference, a field Credo's payload never sends.
        if ($request->hasHeader('X-Credo-Signature') || $request->hasHeader('credo-signature')) {
            return $this->handleCredoWebhook($request);
        }

        if ($request->filled('invoiceRequestReference') && ($request->filled('hash') || $request->hasHeader('Verif-Hash'))) {
            return $this->handleFcmbWebhook($request);
        }

        // TransactPay (2026-10-14): unsigned; recognised by its order
        // reference (camelCase or PascalCase) or its dashboard test ping.
        if ($request->filled('data.orderReference') || $request->filled('Data.OrderReference') || $request->filled('data.OrderReference') || $request->input('notify') === 'test_assess') {
            return $this->handleTransactPayWebhook($request);
        }

        Log::channel('payments')->warning('Webhook payload unrecognized — neither a Credo signature header nor an FCMB hash/invoiceRequestReference pair was present', ['payloadKeys' => array_keys($request->all())]);
        PaymentGatewayLog::record([
            'event_type' => 'WEBHOOK_UNRECOGNIZED',
            'source' => 'webhook',
            'ip_address' => $request->ip(),
            'payload' => $request->all(),
            'message' => 'Neither a Credo signature header nor an FCMB hash/invoiceRequestReference pair was present.',
        ]);

        abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Unrecognized webhook payload - neither a Credo signature header nor an FCMB hash/invoiceRequestReference pair was present.');
    }

    /**
     * Payment routing (proposal, 2026-09-29) §8 — POST /fees/payments/
     * webhook/{gatewayId}, public. The URL itself names which
     * `payment_gateways` row to verify the signature against (its own
     * credentials, not a global Settings group) — no header-sniffing
     * needed, unlike the generic route above. This is the exact URL
     * PaymentGatewayAdminService::serialize() reports as each gateway's
     * webhookUrl.
     */
    public function webhookForGateway(Request $request, int $gatewayId): JsonResponse
    {
        $gateway = \App\Models\Payment\PaymentGateway::query()->find($gatewayId);
        if ($gateway === null) {
            Log::channel('payments')->warning('Webhook received for an unknown gateway id', ['gatewayId' => $gatewayId]);

            abort(Response::HTTP_NOT_FOUND, 'Unknown gateway.');
        }

        return match ($gateway->provider) {
            PaymentGatewayResolver::CREDO => $this->handleCredoWebhook($request, $gateway),
            PaymentGatewayResolver::FCMB => $this->handleFcmbWebhook($request, $gateway),
            PaymentGatewayResolver::TRANSACTPAY => $this->handleTransactPayWebhook($request, $gateway),
            default => abort(Response::HTTP_UNPROCESSABLE_ENTITY, "No webhook handler for provider \"{$gateway->provider}\"."),
        };
    }

    /**
     * fee_workflow.md §6 — public, signature-verified. No Credo webhook
     * signature secret is configured in this environment; every payload is
     * rejected until one is (never process an unverified payload).
     *
     * CONFIRMED 2026-08-27 against Credo's own docs (docs.credocentral.com/
     * docs/go-live-checklist, guides/webhooks/overview) — the originally-
     * guessed scheme (HMAC-SHA512 of the raw payload, keyed by a dedicated
     * "webhook secret") is not how Credo signs webhooks. The real formula
     * is SHA512(Token + businessCode) — but "Token" here is a merchant-
     * chosen secret specified at webhook setup time on Credo's own
     * dashboard, NOT the API secret_key used for initialize/verify calls
     * (an initial guess this session also got wrong, corrected once the
     * actual dashboard fields were checked). Settings group "credo"
     * therefore needs credo_webhook_token (the value your teammate chose
     * when creating the webhook) and credo_business_code (from the Credo
     * dashboard's Settings module — every real transaction response this
     * session has also echoed it back as data.businessCode).
     *
     * $gateway: payment routing (proposal, 2026-09-29) §8 — non-null only
     * when reached via webhookForGateway() above, in which case every
     * credential below reads from this specific row instead of the
     * legacy Settings group, and a payment started on a DIFFERENT gateway
     * than this URL names is logged and ignored (200), not processed.
     */
    private function handleCredoWebhook(Request $request, ?\App\Models\Payment\PaymentGateway $gateway = null): JsonResponse
    {
        // References first (read-only), so the signature can be checked
        // against the credentials of the gateway this payment was actually
        // started on. Found 2026-10-10: the shared /fees/payments/webhook URL
        // only read the legacy Settings group, so a gateway configured on
        // the Payment Gateways screen had every webhook rejected.
        $transRef = $request->input('data.transRef') ?? $request->input('transRef')
            ?? $request->input('data.credoReference') ?? $request->input('credoReference');
        $businessRef = $request->input('data.businessRef') ?? $request->input('businessRef')
            ?? $request->input('data.reference') ?? $request->input('reference');
        $event = strtolower((string) ($request->input('event') ?? 'transaction.unknown'));

        $payment = empty($businessRef) && empty($transRef) ? null : Payment::query()
            ->where(function ($query) use ($businessRef, $transRef) {
                if ($businessRef) {
                    $query->where('reference_number', $businessRef);
                }
                if ($transRef) {
                    $businessRef ? $query->orWhere('gateway_transaction_id', $transRef) : $query->where('gateway_transaction_id', $transRef);
                }
            })
            ->first();

        if (! $this->credoSignatureIsValid($request, $gateway, $payment)) {
            Log::channel('payments')->warning('Credo webhook signature rejected', ['reference' => $businessRef, 'event' => $event]);
            PaymentGatewayLog::record([
                'gateway' => 'credo',
                'event_type' => 'WEBHOOK_SIGNATURE_REJECTED',
                'source' => 'webhook',
                'reference_number' => $businessRef,
                'ip_address' => $request->ip(),
                'payload' => $request->all(),
            ]);
            abort(Response::HTTP_UNAUTHORIZED, 'Invalid webhook signature.');
        }

        abort_if(empty($businessRef) && empty($transRef), Response::HTTP_UNPROCESSABLE_ENTITY, 'Missing transaction reference.');

        // Inbox (2026-10-10): every signed event is stored before it's acted
        // on, unique per (gateway, transaction, event). A redelivery of an
        // event already handled is answered from here, never processed twice;
        // a FAILED one is processed again (and retried by the reconcile job).
        $inboxKey = ['gateway' => 'credo', 'transaction_ref' => mb_substr((string) ($transRef ?: $businessRef), 0, 100), 'event_type' => mb_substr($event, 0, 80)];
        try {
            $inbox = GatewayWebhookEvent::query()->firstOrCreate(
                $inboxKey,
                ['payment_gateway_id' => $gateway?->id ?? $payment?->gateway_id, 'business_ref' => $businessRef, 'payment_id' => $payment?->id, 'payload' => $request->all(), 'status' => 'RECEIVED']
            );
        } catch (\Illuminate\Database\QueryException $e) {
            // Two deliveries of the same event at the same instant: the other
            // one inserted it first (unique key), so use that row (2026-11-16).
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $inbox = GatewayWebhookEvent::query()->where($inboxKey)->firstOrFail();
        }
        if (in_array($inbox->status, ['PROCESSED', 'IGNORED'], true)) {
            Log::channel('payments')->info('Credo webhook redelivery ignored — event already handled', ['inboxId' => $inbox->id, 'event' => $event, 'reference' => $businessRef]);
            PaymentGatewayLog::record(['payment_id' => $payment?->id, 'gateway' => 'credo', 'event_type' => 'WEBHOOK_DUPLICATE_IGNORED', 'source' => 'webhook', 'reference_number' => $businessRef, 'message' => "Event {$event} was already {$inbox->status} (inbox #{$inbox->id})."]);

            return response()->json(['message' => 'Already processed.']);
        }

        if ($payment === null) {
            $inbox->update(['status' => 'UNMATCHED', 'attempts' => $inbox->attempts + 1]);
            PaymentGatewayLog::record([
                'gateway' => 'credo',
                'event_type' => 'WEBHOOK_PAYMENT_NOT_FOUND',
                'source' => 'webhook',
                'reference_number' => $businessRef ?: $transRef,
                'gateway_transaction_id' => $transRef,
                'ip_address' => $request->ip(),
                'payload' => $request->all(),
                'message' => 'Signature was valid but no Payment row matches businessRef/transRef.',
            ]);
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Payment reference not found.');
        }

        // Payment routing (proposal, 2026-09-29) §8 — a valid-signature
        // event for a payment that was actually started on a DIFFERENT
        // gateway row than this URL names is logged and ignored (200),
        // never processed — the sender shouldn't retry forever over a
        // routing mismatch that isn't going to resolve itself.
        if ($gateway !== null && $payment->gateway_id !== null && $payment->gateway_id !== $gateway->id) {
            $inbox->update(['status' => 'IGNORED', 'processed_at' => now(), 'last_error' => 'Different gateway URL than the payment was started on.']);
            Log::channel('payments')->warning('Credo webhook arrived on a different gateway URL than the payment was started on — ignored', ['reference' => $payment->reference_number, 'urlGatewayId' => $gateway->id, 'paymentGatewayId' => $payment->gateway_id]);
            PaymentGatewayLog::record([
                'payment_id' => $payment->id, 'gateway' => 'credo', 'event_type' => 'WEBHOOK_GATEWAY_MISMATCH_IGNORED', 'source' => 'webhook',
                'reference_number' => $payment->reference_number, 'message' => "Event arrived on gateway {$gateway->id}'s URL but this payment started on gateway {$payment->gateway_id}.",
            ]);

            return response()->json(['message' => 'Acknowledged (different gateway).']);
        }

        // The webhook body is unverified, so it never replaces the Credo
        // reference we got from Credo itself at initialize (2026-11-16):
        // otherwise a forged event could point a payment at someone else's
        // successful transaction before re-verification. Only an attempt
        // that has none yet takes it, and verifyPayment() then checks that
        // Credo's answer carries OUR reference (REFERENCE_MISMATCH -> REVIEW).
        if ($transRef && empty($payment->gateway_transaction_id)) {
            $payment->update(['gateway_transaction_id' => $transRef]);
        } elseif ($transRef && $payment->gateway_transaction_id !== $transRef) {
            Log::channel('payments')->warning('Credo webhook transRef differs from the stored Credo reference; the stored one is verified', ['reference' => $payment->reference_number, 'stored' => $payment->gateway_transaction_id, 'webhook' => $transRef]);
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'credo', 'event_type' => 'WEBHOOK_TRANSREF_MISMATCH', 'source' => 'webhook', 'reference_number' => $payment->reference_number, 'gateway_transaction_id' => $payment->gateway_transaction_id, 'message' => "Webhook named transRef {$transRef}; the stored Credo reference was kept and verified instead."]);
        }

        Log::channel('payments')->info('Credo webhook signature accepted', ['reference' => $payment->reference_number, 'transRef' => $transRef, 'event' => $event, 'inboxId' => $inbox->id]);
        PaymentGatewayLog::record([
            'payment_id' => $payment->id,
            'gateway' => 'credo',
            'event_type' => 'WEBHOOK_SIGNATURE_ACCEPTED',
            'source' => 'webhook',
            'reference_number' => $payment->reference_number,
            'gateway_transaction_id' => $transRef,
            'ip_address' => $request->ip(),
            'payload' => $request->all(),
        ]);

        // Settlement notices are informational: the payment itself was
        // already settled by transaction.successful.
        if (str_contains($event, 'settlement')) {
            $inbox->update(['status' => 'IGNORED', 'processed_at' => now(), 'payment_id' => $payment->id]);

            return response()->json(['message' => 'Acknowledged (settlement notice).']);
        }

        // The webhook body is never trusted for the outcome: every event is
        // re-checked against Credo itself (verifyPayment / reversePayment).
        // A gateway error answers 502 so Credo redelivers.
        try {
            $result = $this->payments->processWebhookEvent($inbox, $payment);
        } catch (RuntimeException $e) {
            $inbox->update(['status' => 'FAILED', 'attempts' => $inbox->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::error('Credo webhook re-verification failed', ['reference' => $payment->reference_number, 'event' => $event, 'error' => $e->getMessage()]);
            PaymentGatewayLog::record([
                'payment_id' => $payment->id,
                'gateway' => 'credo',
                'event_type' => 'WEBHOOK_PROCESSING_FAILED',
                'source' => 'webhook',
                'reference_number' => $payment->reference_number,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Payment gateway error: ' . $e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        Log::channel('payments')->info('Credo webhook processed successfully', ['reference' => $payment->reference_number, 'event' => $event, 'status' => $result['status'] ?? null]);
        PaymentGatewayLog::record([
            'payment_id' => $payment->id,
            'gateway' => 'credo',
            'event_type' => 'WEBHOOK_PROCESSED',
            'source' => 'webhook',
            'reference_number' => $payment->reference_number,
            'message' => "Event {$event}; resulting payment status: " . ($result['status'] ?? 'unknown'),
        ]);

        return response()->json($result);
    }

    /**
     * Credo signs webhooks with the `credo-signature` / `X-Credo-Signature`
     * header: HMAC-SHA512 of the raw body keyed by the secret key, or
     * SHA512(webhook token + business code). Checked, in constant time,
     * against every place this event's credentials can live: the gateway the
     * URL names, the gateway the payment was started on, every enabled Credo
     * gateway, and the legacy Settings group.
     */
    private function credoSignatureIsValid(Request $request, ?\App\Models\Payment\PaymentGateway $urlGateway, ?Payment $payment): bool
    {
        $signature = $request->header('credo-signature') ?: $request->header('X-Credo-Signature');
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        // Not $payment->gateway: that's the payment's own `gateway` provider-name
        // column ("credo"), which shadows the relation of the same name.
        $paymentGateway = $payment?->gateway_id !== null ? \App\Models\Payment\PaymentGateway::query()->find($payment->gateway_id) : null;
        $candidates = collect([$urlGateway, $paymentGateway])->filter();
        if ($urlGateway === null) {
            $candidates = $candidates->concat(\App\Models\Payment\PaymentGateway::query()->where('provider', PaymentGatewayResolver::CREDO)->where('is_enabled', true)->get());
        }

        $credentialSets = $candidates->unique('id')->map(fn ($g) => [
            'secret' => $g->credentialValue('secret_key'),
            'token' => $g->credentialValue('webhook_token'),
            'businessCode' => $g->credentialValue('business_code'),
        ])->values()->all();
        if ($urlGateway === null) {
            $credentialSets[] = [
                'secret' => Setting::query()->where('group', 'credo')->where('key', 'credo_secret_key')->value('value'),
                'token' => Setting::query()->where('group', 'credo')->where('key', 'credo_webhook_token')->value('value'),
                'businessCode' => Setting::query()->where('group', 'credo')->where('key', 'credo_business_code')->value('value'),
            ];
        }

        $rawBody = $request->getContent();
        foreach ($credentialSets as $set) {
            if (! empty($set['secret']) && hash_equals(hash_hmac('sha512', $rawBody, $set['secret']), $signature)) {
                return true;
            }
            if (! empty($set['token']) && ! empty($set['businessCode']) && hash_equals(hash('sha512', $set['token'] . $set['businessCode']), $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * TransactPay webhooks (2026-10-14; behaviour from the team's working CDP
     * UNIZIK integration). They are NOT signed, so the body is only a hint of
     * which order changed: it's never trusted for the outcome. Every event is
     *  1. optionally gated by a shared secret — when the gateway has a
     *     webhook_secret, the URL must carry ?secret=<it> (compared in
     *     constant time);
     *  2. stored once in the inbox per (order reference, status) — a
     *     redelivery is answered from there, never processed twice;
     *  3. re-verified with TransactPay's verify API using OUR secret key
     *     (PaymentService::processWebhookEvent → verifyPayment /
     *     reversePayment), so a forged or replayed body can't mark anything
     *     paid;
     *  4. answered 503 when TransactPay can't be reached, so it redelivers
     *     (the reconcile job also retries FAILED inbox events).
     * Orders this portal didn't create (payouts, other apps on the same
     * merchant) are acknowledged 200 and ignored. Every step is logged.
     */
    private function handleTransactPayWebhook(Request $request, ?\App\Models\Payment\PaymentGateway $gateway = null): JsonResponse
    {
        $payload = $request->all();
        $data = $payload['data'] ?? $payload['Data'] ?? null;
        $data = is_array($data) ? $data : $payload;
        $field = fn (array $array, string $key) => $array[$key] ?? $array[ucfirst($key)] ?? null;

        // Our references only use A-Z, 0-9 and "-": anything after is noise
        // TransactPay may add (e.g. "?order_payment_reference=…").
        $rawReference = $field($data, 'orderReference');
        $reference = is_string($rawReference) && preg_match('/^[A-Za-z0-9-]+/', trim($rawReference), $m) ? $m[0] : null;
        $statusText = strtolower(trim((string) ($field($data, 'status') ?? 'unknown')));
        $event = 'transaction.' . (preg_replace('/[^a-z]+/', '-', $statusText) ?: 'unknown');
        $payment = $reference === null ? null : Payment::query()->where('reference_number', $reference)->first();

        if ($gateway !== null) {
            PaymentGatewayLog::record(['gateway' => 'transactpay', 'event_type' => 'WEBHOOK_RECEIVED', 'source' => 'webhook', 'reference_number' => $reference, 'ip_address' => $request->ip(), 'payload' => $payload]);
        }

        if (! $this->transactPayWebhookSecretIsValid($request, $gateway, $payment)) {
            Log::channel('payments')->warning('TransactPay webhook rejected: bad or missing ?secret', ['reference' => $reference, 'ip' => $request->ip()]);
            PaymentGatewayLog::record(['gateway' => 'transactpay', 'event_type' => 'WEBHOOK_SIGNATURE_REJECTED', 'source' => 'webhook', 'reference_number' => $reference, 'ip_address' => $request->ip(), 'message' => 'Bad or missing ?secret on the TransactPay webhook URL.']);
            abort(Response::HTTP_UNAUTHORIZED, 'Invalid webhook secret.');
        }

        if (($payload['notify'] ?? null) === 'test_assess') {
            PaymentGatewayLog::record(['gateway' => 'transactpay', 'event_type' => 'WEBHOOK_TEST', 'source' => 'webhook', 'ip_address' => $request->ip(), 'message' => 'TransactPay dashboard test ping — the webhook URL is reachable.']);

            return response()->json(['status' => 'success', 'message' => 'Webhook test successful; handler is reachable.']);
        }

        if ($reference === null) {
            PaymentGatewayLog::record(['gateway' => 'transactpay', 'event_type' => 'WEBHOOK_IGNORED', 'source' => 'webhook', 'ip_address' => $request->ip(), 'payload' => $payload, 'message' => 'No order reference in the payload (e.g. a payout notice).']);

            return response()->json(['received' => true, 'result' => 'ignored']);
        }

        $inbox = GatewayWebhookEvent::query()->firstOrCreate(
            ['gateway' => 'transactpay', 'transaction_ref' => mb_substr($reference, 0, 100), 'event_type' => mb_substr($event, 0, 80)],
            ['payment_gateway_id' => $gateway?->id ?? $payment?->gateway_id, 'business_ref' => $reference, 'payment_id' => $payment?->id, 'payload' => $payload, 'status' => 'RECEIVED']
        );
        if (in_array($inbox->status, ['PROCESSED', 'IGNORED', 'UNMATCHED'], true)) {
            PaymentGatewayLog::record(['payment_id' => $payment?->id, 'gateway' => 'transactpay', 'event_type' => 'WEBHOOK_DUPLICATE_IGNORED', 'source' => 'webhook', 'reference_number' => $reference, 'message' => "Event {$event} was already {$inbox->status} (inbox #{$inbox->id})."]);

            return response()->json(['received' => true, 'result' => 'duplicate']);
        }

        if ($payment === null) {
            $inbox->update(['status' => 'UNMATCHED', 'attempts' => $inbox->attempts + 1, 'processed_at' => now()]);
            PaymentGatewayLog::record(['gateway' => 'transactpay', 'event_type' => 'WEBHOOK_PAYMENT_NOT_FOUND', 'source' => 'webhook', 'reference_number' => $reference, 'ip_address' => $request->ip(), 'payload' => $payload, 'message' => 'No payment in this portal has this order reference (another app on the same TransactPay account?).']);

            return response()->json(['received' => true, 'result' => 'ignored']);
        }

        if ($gateway !== null && $payment->gateway_id !== null && $payment->gateway_id !== $gateway->id) {
            $inbox->update(['status' => 'IGNORED', 'processed_at' => now(), 'last_error' => 'Different gateway URL than the payment was started on.']);
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'transactpay', 'event_type' => 'WEBHOOK_GATEWAY_MISMATCH_IGNORED', 'source' => 'webhook', 'reference_number' => $reference, 'message' => "Event arrived on gateway {$gateway->id}'s URL but this payment started on gateway {$payment->gateway_id}."]);

            return response()->json(['received' => true, 'result' => 'ignored']);
        }

        PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'transactpay', 'event_type' => 'WEBHOOK_ACCEPTED', 'source' => 'webhook', 'reference_number' => $reference, 'ip_address' => $request->ip(), 'payload' => $payload, 'message' => "Event {$event} (unsigned) accepted; re-verifying with TransactPay."]);

        try {
            $result = $this->payments->processWebhookEvent($inbox, $payment);
        } catch (RuntimeException $e) {
            $inbox->update(['status' => 'FAILED', 'attempts' => $inbox->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::channel('payments')->error('TransactPay webhook re-verification failed', ['reference' => $reference, 'event' => $event, 'error' => $e->getMessage()]);
            PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'transactpay', 'event_type' => 'WEBHOOK_PROCESSING_FAILED', 'source' => 'webhook', 'reference_number' => $reference, 'message' => mb_substr($e->getMessage(), 0, 500)]);

            // Non-2xx so TransactPay redelivers; the reconcile job retries it too.
            return response()->json(['received' => true, 'result' => 'retry'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        Log::channel('payments')->info('TransactPay webhook processed', ['reference' => $reference, 'event' => $event, 'status' => $result['status'] ?? null]);
        PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'transactpay', 'event_type' => 'WEBHOOK_PROCESSED', 'source' => 'webhook', 'reference_number' => $reference, 'message' => "Event {$event}; resulting payment status: " . ($result['status'] ?? 'unknown')]);

        return response()->json(['received' => true, 'result' => 'processed', 'status' => $result['status'] ?? null]);
    }

    /**
     * The optional ?secret= gate for TransactPay webhooks. Checked against
     * every webhook_secret this event could belong to: the gateway the URL
     * names, the gateway the payment was started on, and (shared URL) every
     * enabled TransactPay gateway. No secret configured anywhere → open
     * (safe: the outcome always comes from a re-verify, never the body).
     */
    private function transactPayWebhookSecretIsValid(Request $request, ?\App\Models\Payment\PaymentGateway $urlGateway, ?Payment $payment): bool
    {
        $paymentGateway = $payment?->gateway_id !== null ? \App\Models\Payment\PaymentGateway::query()->find($payment->gateway_id) : null;
        $candidates = collect([$urlGateway, $paymentGateway])->filter();
        if ($urlGateway === null) {
            $candidates = $candidates->concat(\App\Models\Payment\PaymentGateway::query()->where('provider', PaymentGatewayResolver::TRANSACTPAY)->where('is_enabled', true)->get());
        }
        $secrets = $candidates->unique('id')->map(fn ($g) => (string) $g->credentialValue('webhook_secret'))->filter()->values();

        if ($secrets->isEmpty()) {
            return true;
        }
        $given = (string) $request->query('secret', '');

        return $given !== '' && $secrets->contains(fn (string $secret) => hash_equals($secret, $given));
    }

    /**
     * web-payment-api-documentation/webhook-notification.md, confirmed
     * 2026-09-10. Signature: SHA-512 of
     * "amount|reference|invoiceRequestReference|transactionDate|secretKey"
     * — note this uses BOTH FCMB's own `reference` AND our
     * `invoiceRequestReference` (the reference WE gave at checkout
     * creation, matches Payment.reference_number), unlike the
     * create/verify hashes elsewhere in FcmbGatewayClient which only use
     * one of the two. Response contract is unusual: must return
     * {"handshakeId": ...}, with the SAME notification retried getting
     * the SAME id back and a genuinely new notification getting a new
     * one - handled by deriving it deterministically from the
     * notification's own identifying fields rather than storing
     * anything, so a retry naturally reproduces the same value with no
     * extra state to manage.
     *
     * $gateway: see handleCredoWebhook()'s own docblock on this parameter.
     */
    private function handleFcmbWebhook(Request $request, ?\App\Models\Payment\PaymentGateway $gateway = null): JsonResponse
    {
        $secretKey = $gateway?->credentialValue('secret_key') ?? Setting::query()->where('group', 'fcmb')->where('key', 'fcmb_secret_key')->value('value');
        abort_if(empty($secretKey), Response::HTTP_UNAUTHORIZED, 'FCMB webhook is not configured.');

        $amount = $request->input('amount');
        $fcmbReference = $request->input('reference');
        $invoiceRequestReference = $request->input('invoiceRequestReference');
        $transactionDate = $request->input('transactionDate');
        $providedHash = $request->input('hash') ?: $request->header('Verif-Hash');

        // Confirmed 2026-09-27 against a real webhook call (paymentId 81):
        // the plain JSON "amount" (e.g. 90000) hashes to something FCMB
        // never signed — their own example payload's amount (107.5000)
        // was the clue. FCMB signs amount formatted to 4 decimal places,
        // not however JSON happened to serialize it. This was rejecting
        // every real webhook until now.
        $amountForHash = number_format((float) $amount, 4, '.', '');
        $expected = hash('sha512', "{$amountForHash}|{$fcmbReference}|{$invoiceRequestReference}|{$transactionDate}|{$secretKey}");

        if (! is_string($providedHash) || ! hash_equals($expected, $providedHash)) {
            Log::channel('payments')->warning('FCMB webhook signature rejected', ['invoiceRequestReference' => $invoiceRequestReference, 'fcmbReference' => $fcmbReference]);
            PaymentGatewayLog::record([
                'gateway' => 'fcmb',
                'event_type' => 'WEBHOOK_SIGNATURE_REJECTED',
                'source' => 'webhook',
                'reference_number' => $invoiceRequestReference,
                'gateway_transaction_id' => $fcmbReference,
                'ip_address' => $request->ip(),
                'payload' => $request->all(),
            ]);
            abort(Response::HTTP_UNAUTHORIZED, 'Invalid FCMB webhook signature.');
        }

        // Computed here (not just at the very end, as before) so the
        // gateway-mismatch early-return below can still answer FCMB's own
        // required {"handshakeId": ...} contract — a malformed response
        // shape there would make FCMB retry this notification forever.
        $fcmbStatus = (string) $request->input('status');
        $handshakeSeed = hash('sha256', "{$fcmbReference}|{$invoiceRequestReference}|{$fcmbStatus}|{$transactionDate}");
        $handshakeId = sprintf(
            '%s-%s-%s-%s-%s',
            substr($handshakeSeed, 0, 8),
            substr($handshakeSeed, 8, 4),
            substr($handshakeSeed, 12, 4),
            substr($handshakeSeed, 16, 4),
            substr($handshakeSeed, 20, 12)
        );

        Log::channel('payments')->info('FCMB webhook signature accepted, re-verifying', ['invoiceRequestReference' => $invoiceRequestReference, 'fcmbReference' => $fcmbReference, 'status' => $request->input('status')]);
        $fcmbPayment = Payment::query()->where('reference_number', $invoiceRequestReference)->first();

        // Payment routing (proposal, 2026-09-29) §8 — see handleCredoWebhook()'s own identical check.
        if ($gateway !== null && $fcmbPayment !== null && $fcmbPayment->gateway_id !== null && $fcmbPayment->gateway_id !== $gateway->id) {
            Log::channel('payments')->warning('FCMB webhook arrived on a different gateway URL than the payment was started on — ignored', ['invoiceRequestReference' => $invoiceRequestReference, 'urlGatewayId' => $gateway->id, 'paymentGatewayId' => $fcmbPayment->gateway_id]);
            PaymentGatewayLog::record([
                'payment_id' => $fcmbPayment->id, 'gateway' => 'fcmb', 'event_type' => 'WEBHOOK_GATEWAY_MISMATCH_IGNORED', 'source' => 'webhook',
                'reference_number' => $invoiceRequestReference, 'message' => "Event arrived on gateway {$gateway->id}'s URL but this payment started on gateway {$fcmbPayment->gateway_id}.",
            ]);

            return response()->json(['handshakeId' => $handshakeId]);
        }

        PaymentGatewayLog::record([
            'payment_id' => $fcmbPayment?->id,
            'gateway' => 'fcmb',
            'event_type' => 'WEBHOOK_SIGNATURE_ACCEPTED',
            'source' => 'webhook',
            'reference_number' => $invoiceRequestReference,
            'gateway_transaction_id' => $fcmbReference,
            'ip_address' => $request->ip(),
            'payload' => $request->all(),
        ]);

        // invoiceRequestReference is OUR reference (Payment.reference_number) -
        // FCMB's own `reference` field is its internal transaction id, not
        // something we ever stored a Payment against.
        //
        // Bug fixed 2026-09-16 (webhook reliability, confirmed live): same
        // missing try/catch as handleCredoWebhook() above — see its
        // comment for the full reasoning. Confirmed this exact call path
        // can throw for real: re-verifying one of this deployment's own
        // abandoned FCMB payment attempts (never completed at checkout)
        // via the generic verify() route 500'd uncaught before that route
        // got the same fix.
        try {
            $fcmbResult = $this->payments->verifyPayment($invoiceRequestReference, [], null, 'webhook');
        } catch (RuntimeException $e) {
            Log::error('FCMB webhook re-verification failed', ['invoiceRequestReference' => $invoiceRequestReference, 'error' => $e->getMessage()]);
            PaymentGatewayLog::record([
                'payment_id' => $fcmbPayment?->id,
                'gateway' => 'fcmb',
                'event_type' => 'WEBHOOK_PROCESSING_FAILED',
                'source' => 'webhook',
                'reference_number' => $invoiceRequestReference,
                'gateway_transaction_id' => $fcmbReference,
                'message' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Payment gateway error: ' . $e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        Log::channel('payments')->info('FCMB webhook processed successfully', ['invoiceRequestReference' => $invoiceRequestReference, 'fcmbReference' => $fcmbReference]);
        PaymentGatewayLog::record([
            'payment_id' => $fcmbPayment?->id,
            'gateway' => 'fcmb',
            'event_type' => 'WEBHOOK_PROCESSED',
            'source' => 'webhook',
            'reference_number' => $invoiceRequestReference,
            'gateway_transaction_id' => $fcmbReference,
            'message' => 'Resulting payment status: ' . ($fcmbResult['status'] ?? 'unknown'),
        ]);

        return response()->json(['handshakeId' => $handshakeId]);
    }

    public function show(Request $request, Payment $payment): JsonResponse
    {
        $payment->load('invoice.feeType.majorProgram', 'invoice.student.program');
        $user = $this->requireAdminOrOwner($request, $payment->invoice->user_id);
        $this->assertInvoiceInScope($user, $payment->invoice);   // A33.3

        return response()->json(['data' => $this->serialize($payment)]);
    }

    /**
     * GET /fees/payments/{payment}/gateway-logs — the full interaction
     * timeline for one payment: every webhook touchpoint (received,
     * signature accepted/rejected, processed/failed) and every verify
     * attempt (manual/redirect/webhook), oldest first. Added 2026-09-22,
     * direct request: "I want our payments table to show all the logs
     * about a payment, everything... showing the interaction pattern, so
     * we're sure the webhook is working before i revert to the fcmb guys."
     * This is the concrete answer to that — a webhook-source row here
     * proves the gateway's own server actually called this deployment for
     * this payment; its absence, alongside redirect/manual rows that DID
     * verify successfully, proves it didn't.
     */
    public function gatewayLogs(Request $request, Payment $payment): JsonResponse
    {
        $payment->load('invoice.student.program');
        $user = $this->requireAdminOrOwner($request, $payment->invoice->user_id);
        $this->assertInvoiceInScope($user, $payment->invoice);   // A33.3

        // The very first "did anything even arrive" rows (WEBHOOK_RECEIVED,
        // WEBHOOK_UNRECOGNIZED, WEBHOOK_SIGNATURE_REJECTED for an unknown
        // reference) are written before payment_id can be resolved — see
        // PaymentController::webhook()'s own comment — so payment_id alone
        // would silently hide a real webhook attempt that never got this
        // far. Matching by reference_number too closes that gap: without
        // it, this endpoint could show "no events" for a payment that DID
        // get a webhook call FCMB's server made, just one that failed
        // before matching.
        $logs = PaymentGatewayLog::query()
            ->where('payment_id', $payment->id)
            ->orWhere(fn ($q) => $q->whereNull('payment_id')->where('reference_number', $payment->reference_number))
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => [
                'paymentId' => $payment->id,
                'referenceNumber' => $payment->reference_number,
                'gateway' => $payment->gateway,
                'gatewayTransactionId' => $payment->gateway_transaction_id,
                'status' => $payment->status,
                'webhookReceivedAt' => optional($payment->webhook_received_at)?->toISOString(),
                'verifiedVia' => $payment->verified_via,
                'events' => $logs->map(fn(PaymentGatewayLog $log) => [
                    'id' => $log->id,
                    'eventType' => $log->event_type,
                    'source' => $log->source,
                    'gateway' => $log->gateway,
                    'gatewayTransactionId' => $log->gateway_transaction_id,
                    'ipAddress' => $log->ip_address,
                    'message' => $log->message,
                    'payload' => $log->payload,
                    'createdAt' => optional($log->created_at)?->toISOString(),
                ])->values()->all(),
            ],
        ]);
    }

    public function byInvoice(Request $request, int $invoiceId): JsonResponse
    {
        $invoice = Invoice::query()->with('student.program')->findOrFail($invoiceId);
        $user = $this->requireAdminOrOwner($request, $invoice->user_id);
        $this->assertInvoiceInScope($user, $invoice);   // A33.3

        $payments = Payment::query()->with('invoice.feeType.majorProgram')->where('invoice_id', $invoiceId)->orderByDesc('id')->get();

        return response()->json(['data' => $payments->map(fn(Payment $p) => $this->serialize($p))->values()->all()]);
    }

    /**
     * A33 item 3 — the invoice's owner always passes; staff must have the invoice's major program
     * (the student's program's, else the fee type's own scope) inside their scope. An invoice with
     * no resolvable major program (e.g. an applicant's application-fee invoice) is in scope for everyone.
     */
    private function assertInvoiceInScope(\App\Models\User $user, Invoice $invoice): void
    {
        if ($user->id === $invoice->user_id) {
            return;
        }
        $invoice->loadMissing('feeType');
        $this->assertMajorProgramInScope($user, $invoice->student?->program?->major_program_id ?? $invoice->feeType?->major_program_id);
    }

    /**
     * GET /fees/payments — cross-student payment ledger (A34). Admin/staff or anyone holding
     * financial-transactions.view (Bursary, Dean, Director…), scoped to the caller's major
     * programs; ?majorProgramId= narrows. Filters: sessionId, method, status, dateFrom, dateTo
     * (paid_at, else created_at), search (reference, matric number, payer's name, email or
     * username), page, limit.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAdminOrPermission($request, 'financial-transactions.view');
        $request->validate([
            'majorProgramId' => ['nullable', 'integer'], 'sessionId' => ['nullable', 'integer'], 'method' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'string', 'max:20'], 'dateFrom' => ['nullable', 'date'], 'dateTo' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Payment::query()->with(['invoice.feeType.majorProgram', 'invoice.student.program', 'invoice.student.user', 'invoice.session']);

        $scopeIds = $this->resolveMajorProgramScopeIds($user, $request);
        if ($scopeIds !== null) {
            $query->whereHas('invoice', fn ($i) => $i->where(function ($w) use ($scopeIds) {
                $w->whereHas('student.program', fn ($p) => $p->whereIn('major_program_id', $scopeIds ?: [0]))
                    ->orWhere(fn ($n) => $n->whereDoesntHave('student')->whereHas('feeType', fn ($f) => $f->whereIn('major_program_id', $scopeIds ?: [0])));
            }));
        }

        $query
            // The payment's own session (2026-11-26), else its invoice's when it has none.
            ->when($request->filled('sessionId'), fn ($q) => $q->where(fn ($w) => $w->where('session_id', $request->integer('sessionId'))
                ->orWhere(fn ($n) => $n->whereNull('session_id')->whereHas('invoice', fn ($i) => $i->where('session_id', $request->integer('sessionId'))))))
            ->when($request->filled('method'), fn ($q) => $q->where('method', strtoupper((string) $request->query('method'))))
            ->when($request->filled('status'), fn ($q) => $q->where('status', strtoupper((string) $request->query('status'))))
            ->when($request->filled('dateFrom'), fn ($q) => $q->whereRaw('COALESCE(paid_at, created_at) >= ?', [$request->date('dateFrom')->startOfDay()]))
            ->when($request->filled('dateTo'), fn ($q) => $q->whereRaw('COALESCE(paid_at, created_at) <= ?', [$request->date('dateTo')->endOfDay()]))
            ->when($request->filled('search'), function ($q) use ($request) {
                $raw = trim((string) $request->query('search'));
                $term = '%'.$raw.'%';
                $q->where(fn ($w) => $w->where('reference_number', 'like', $term)
                    ->orWhere('gateway_transaction_id', 'like', $term)
                    ->orWhereHas('invoice.student', fn ($s) => $s->where('matric_number', 'like', $term))
                    // 2026-11-26: the payer's name (either order), email or username.
                    ->orWhereHas('invoice.user', fn ($u) => $u->where('email', 'like', $term)->orWhere('username', 'like', $term)
                        ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", [$term])
                        ->orWhereRaw("CONCAT_WS(' ', last_name, first_name) LIKE ?", [$term])));
            });

        $paginator = $query->orderByDesc('id')->paginate(min(max((int) $request->integer('limit', 20), 1), 100));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (Payment $p) => $this->serializeLedgerRow($p))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    private function serializeLedgerRow(Payment $p): array
    {
        $inv = $p->invoice;
        $student = $inv?->student;

        return $this->serialize($p) + [
            'invoice' => $inv === null ? null : ['id' => $inv->id, 'invoiceNumber' => $inv->invoice_number, 'feeType' => ['name' => $inv->feeType?->name], 'session' => $inv->session ? ['id' => $inv->session->id, 'name' => $inv->session->name] : null],
            'student' => $student === null ? null : [
                'id' => $student->id, 'matricNumber' => $student->matric_number,
                'fullName' => trim(($student->user?->first_name ?? '').' '.($student->user?->last_name ?? '')),
                'programName' => $student->program?->name,
            ],
            'createdAt' => optional($p->created_at)?->toISOString(),
        ];
    }

    private function serialize(Payment $p): array
    {
        // majorProgramId/majorProgramName added 2026-09-16 — admins
        // reconciling payments need to see which program each one is for
        // at a glance, same reasoning as PaymentService::invoiceVerifyShape().
        $feeType = $p->invoice?->feeType;

        return [
            'id' => $p->id,
            'invoiceId' => $p->invoice_id,
            'amount' => number_format((float) $p->amount, 2, '.', ''),
            'method' => $p->method,
            'referenceNumber' => $p->reference_number,
            'gatewayTransactionId' => $p->gateway_transaction_id,
            'status' => $p->status,
            'paidAt' => optional($p->paid_at)?->toISOString(),
            'verifiedAt' => optional($p->verified_at)?->toISOString(),
            'webhookReceivedAt' => optional($p->webhook_received_at)?->toISOString(),
            'verifiedVia' => $p->verified_via,
            // 2026-10-10 — REVIEW / OVERPAID / REVERSED / EXPIRED context for admins.
            'reviewReason' => $p->review_reason,
            // 2026-10-27 — the gateway's own answer (e.g. PG04 "card was declined") and its plain meaning.
            'gatewayResponseCode' => $p->gateway_response_code,
            'gatewayResponseMessage' => $p->gateway_response_message,
            'outcomeMessage' => $p->outcomeMessage(),
            'refundDue' => (bool) $p->refund_due,
            'isTestMode' => (bool) $p->is_test_mode,
            'expiresAt' => optional($p->expires_at)?->toISOString(),
            'majorProgramId' => $feeType?->major_program_id,
            'majorProgramName' => $feeType?->majorProgram?->name,
            // The academic session the payment belongs to (2026-11-25): by its date, else the invoice's.
            'session' => $p->session_id !== null ? ['id' => (int) $p->session_id, 'name' => $p->session?->name] : null,
            'sessionSource' => $p->session_source,
        ];
    }
}
