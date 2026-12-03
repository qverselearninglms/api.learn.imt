<?php

namespace Tests\Feature\Fee;

use App\Models\Payment\FeeType;
use App\Models\Payment\GatewayWebhookEvent;
use App\Models\Payment\Invoice;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGateway;
use App\Models\Payment\PaymentGatewayLog;
use App\Models\Payment\PaymentReconcileRun;
use App\Models\Payment\PaymentTransaction;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Credo gateway safety (2026-10-10): one open attempt per invoice, retries
 * that reuse the link or answer "already paid", Idempotency-Key replay,
 * pending never read as failed, strict amount/reference checks, overpayment
 * and reversal handling, the webhook inbox, and the live/test guard. Credo's
 * HTTP API is faked, so the real client, resolver and service all run.
 */
class CredoPaymentSafetyTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = 'https://credo.example';
    private const TOKEN = 'webhook-token-test';
    private const BUSINESS = 'BUS-CODE-1';

    private User $student;
    private Invoice $invoice;
    private PaymentGateway $gateway;
    private int $initializeCalls = 0;
    /** @var array<string, array<string, mixed>> reference → Credo verify `data` */
    private array $verifyAnswers = [];
    private int $nextCredoRef = 1;
    private User $admin;
    /** When set, every verify call answers with this [status, body] instead. */
    private ?array $verifyHttpError = null;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'cr' . substr(md5(uniqid('', true)), 0, 8);
        $this->student = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Pay', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        $admin = User::query()->create(['email' => "a$u@test.local", 'username' => "a$u", 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);
        $this->admin = $admin;

        $feeType = FeeType::query()->create(['name' => "Fee $u", 'category' => 'TUITION', 'amount' => 5000, 'is_active' => true]);
        $this->invoice = Invoice::query()->create([
            'user_id' => $this->student->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $feeType->id,
            'amount' => 5000, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $admin->id,
        ]);

        $this->gateway = app(PaymentGatewayAdminService::class)->create([
            'provider' => 'credo', 'displayName' => "Credo $u", 'environment' => 'LIVE', 'isEnabled' => true,
            'credentials' => ['public_key' => 'pk', 'secret_key' => 'sk', 'base_url' => self::BASE, 'webhook_token' => self::TOKEN, 'business_code' => self::BUSINESS],
        ], $admin);
        MajorProgramGatewayAssignment::query()->updateOrCreate(['major_program_id' => null], ['gateway_id' => $this->gateway->id, 'fallback_gateway_id' => null, 'failover_active' => false]);

        Http::fake(function (HttpRequest $request) {
            if (str_ends_with($request->url(), '/transaction/initialize')) {
                $this->initializeCalls++;

                return Http::response(['data' => ['authorizationUrl' => 'https://pay.example/' . $request['reference'], 'credoReference' => 'CR-' . ($this->nextCredoRef++)]]);
            }
            if (preg_match('#/transaction/([^/]+)/verify$#', $request->url(), $m)) {
                if ($this->verifyHttpError !== null) {
                    return Http::response($this->verifyHttpError[1], $this->verifyHttpError[0]);
                }
                $payment = Payment::query()->where('gateway_transaction_id', urldecode($m[1]))->orWhere('reference_number', urldecode($m[1]))->first();

                return Http::response(['data' => $this->verifyAnswers[$payment?->reference_number] ?? ['status' => 5, 'statusMessage' => 'Transaction in progress']]);
            }

            return Http::response([], 404);
        });
    }

    private function initiate(array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->student, 'api')->withHeaders($headers)
            ->postJson('/api/v1/fees/payments/initiate', ['invoiceId' => $this->invoice->id, 'amount' => 5000, 'method' => 'GATEWAY']);
    }

    private function paid(string $reference, float $naira = 5000, ?string $businessRef = null): void
    {
        $this->verifyAnswers[$reference] = ['status' => 0, 'statusMessage' => 'Successfully processed', 'transAmount' => $naira, 'currencyCode' => 'NGN', 'businessRef' => $businessRef ?? $reference];
    }

    public function test_a_retry_while_the_attempt_is_open_returns_the_same_link_and_never_creates_a_second_payment(): void
    {
        $first = $this->initiate()->assertCreated()->json();
        $second = $this->initiate()->assertCreated()->json();

        $this->assertSame($first['referenceNumber'], $second['referenceNumber']);
        $this->assertSame($first['checkoutUrl'], $second['checkoutUrl']);
        $this->assertTrue($second['reused']);
        $this->assertSame(1, $this->initializeCalls, 'Credo was asked for only one checkout link.');
        $this->assertSame(1, Payment::query()->where('invoice_id', $this->invoice->id)->count());
        $this->assertTrue(PaymentGatewayLog::query()->where('event_type', 'PAYMENT_ATTEMPT_REUSED')->where('reference_number', $first['referenceNumber'])->exists());
    }

    public function test_a_retry_after_paying_is_told_already_paid_instead_of_being_charged_again(): void
    {
        $first = $this->initiate()->json();
        $this->paid($first['referenceNumber']); // paid, but the browser never came back

        $retry = $this->initiate()->assertCreated()->json();

        $this->assertTrue($retry['alreadyPaid']);
        $this->assertNull($retry['checkoutUrl']);
        $this->assertSame('PAID', $this->invoice->fresh()->status);
        $this->assertSame(1, $this->initializeCalls);
        $this->assertSame('COMPLETED', Payment::query()->where('reference_number', $first['referenceNumber'])->value('status'));
    }

    public function test_an_expired_attempt_is_superseded_and_paying_it_later_is_flagged_as_overpaid(): void
    {
        $first = $this->initiate()->json();
        Payment::query()->where('reference_number', $first['referenceNumber'])->update(['expires_at' => now()->subMinute()]);

        $second = $this->initiate()->json();
        $this->assertNotSame($first['referenceNumber'], $second['referenceNumber']);
        $this->assertSame('SUPERSEDED', Payment::query()->where('reference_number', $first['referenceNumber'])->value('status'));

        // Both links get paid: the new one first, then the old one (late).
        $this->paid($second['referenceNumber']);
        $this->paid($first['referenceNumber']);
        $service = app(PaymentService::class);
        $service->verifyPayment($second['referenceNumber'], [], null, 'webhook');
        $late = $service->verifyPayment($first['referenceNumber'], [], null, 'webhook');

        $this->assertSame('COMPLETED', $late['status']);
        $this->assertTrue($late['refundDue']);
        $this->assertSame('OVERPAID', $late['reviewReason']);
        $this->assertTrue(PaymentGatewayLog::query()->where('event_type', 'OVERPAYMENT_DETECTED')->where('reference_number', $first['referenceNumber'])->exists());
    }

    public function test_an_idempotency_key_replays_the_first_response_and_rejects_a_different_body(): void
    {
        $key = 'key-' . uniqid();
        $first = $this->initiate(['Idempotency-Key' => $key])->assertCreated();
        $replay = $this->initiate(['Idempotency-Key' => $key])->assertCreated();

        $this->assertSame('true', $replay->headers->get('Idempotent-Replayed'));
        $this->assertSame($first->json('referenceNumber'), $replay->json('referenceNumber'));

        $this->actingAs($this->student, 'api')->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/v1/fees/payments/initiate', ['invoiceId' => $this->invoice->id, 'amount' => 4000, 'method' => 'GATEWAY'])
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    }

    public function test_a_still_in_progress_answer_never_marks_the_payment_failed(): void
    {
        $ref = $this->initiate()->json('referenceNumber');

        $this->actingAs($this->student, 'api')->postJson("/api/v1/fees/payments/verify/{$ref}")->assertOk()->assertJsonPath('status', 'PENDING');
        $this->actingAs($this->student, 'api')->getJson("/api/v1/fees/payments/{$ref}/status")->assertOk()->assertJsonPath('status', 'PENDING');
        $this->assertTrue(PaymentGatewayLog::query()->where('event_type', 'VERIFY_STILL_PENDING')->where('reference_number', $ref)->exists());
    }

    public function test_an_underpaid_or_mismatched_success_is_held_for_review_not_counted(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->paid($ref, naira: 50); // Credo collected ₦50 for a ₦5,000 invoice

        $result = app(PaymentService::class)->verifyPayment($ref, [], null, 'webhook');

        $this->assertSame('REVIEW', $result['status']);
        $this->assertSame('AMOUNT_MISMATCH', $result['reviewReason']);
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
    }

    public function test_the_shared_webhook_url_verifies_with_the_payments_gateway_and_handles_each_event_once(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->paid($ref);
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $body = ['event' => 'transaction.successful', 'data' => ['businessRef' => $ref, 'transRef' => $payment->gateway_transaction_id]];
        $headers = ['X-Credo-Signature' => hash('sha512', self::TOKEN . self::BUSINESS)];

        $this->postJson('/api/v1/fees/payments/webhook', $body, $headers)->assertOk()->assertJsonPath('status', 'COMPLETED');
        $this->postJson('/api/v1/fees/payments/webhook', $body, $headers)->assertOk()->assertJsonPath('message', 'Already processed.');

        $this->assertSame(1, GatewayWebhookEvent::query()->where('business_ref', $ref)->count());
        $this->assertSame('PROCESSED', GatewayWebhookEvent::query()->where('business_ref', $ref)->value('status'));
        $this->assertSame('PAID', $this->invoice->fresh()->status);

        $this->postJson('/api/v1/fees/payments/webhook', $body, ['X-Credo-Signature' => 'forged'])->assertStatus(401);
    }

    public function test_a_reversal_reverts_the_payment_and_the_invoice_once_credo_confirms_it(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->paid($ref);
        app(PaymentService::class)->verifyPayment($ref, [], null, 'webhook');
        $this->assertSame('PAID', $this->invoice->fresh()->status);

        $this->verifyAnswers[$ref] = ['status' => 3, 'statusMessage' => 'Transaction reversed'];
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->postJson('/api/v1/fees/payments/webhook', ['event' => 'transaction.transfer.reverse', 'data' => ['businessRef' => $ref, 'transRef' => $payment->gateway_transaction_id]], ['X-Credo-Signature' => hash('sha512', self::TOKEN . self::BUSINESS)])->assertOk();

        $this->assertSame('REVERSED', $payment->fresh()->status);
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
    }

    public function test_a_test_mode_gateway_is_refused_on_production_unless_allowed(): void
    {
        $this->gateway->credentials()->where('field', 'base_url')->update(['value' => 'https://api.credodemo.com']);
        $this->gateway->unsetRelation('credentials');
        $this->app['env'] = 'production';

        $this->initiate()->assertStatus(503)->assertJsonPath('code', 'GATEWAY_IN_TEST_MODE');
        $this->assertSame(0, $this->initializeCalls);

        config(['payments.allow_test_gateway' => true]);
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');
        $this->assertTrue((bool) Payment::query()->where('reference_number', $ref)->value('is_test_mode'));
    }

    public function test_test_payments_are_allowed_from_the_portal_and_switch_off_when_the_gateway_goes_live(): void
    {
        $admin = app(PaymentGatewayAdminService::class);
        $this->app['env'] = 'production';

        // Demo URL saved, even with LIVE picked: the label follows the URL.
        $gateway = $admin->update($this->gateway, ['environment' => 'LIVE', 'credentials' => ['base_url' => 'https://api.credodemo.com']], $this->admin);
        $this->assertSame('TEST', $gateway->environment);
        $this->assertTrue($admin->serialize($gateway)['testPaymentsBlocked']);
        $this->initiate()->assertStatus(503)->assertJsonPath('code', 'GATEWAY_IN_TEST_MODE');

        // The portal switch lets demo payments through, tagged as test payments.
        $gateway = $admin->update($gateway, ['allowTestPayments' => true], $this->admin);
        $this->assertFalse($admin->serialize($gateway)['testPaymentsBlocked']);
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');
        $this->assertTrue((bool) Payment::query()->where('reference_number', $ref)->value('is_test_mode'));

        // Live URL + keys: environment becomes LIVE and the switch clears itself.
        $gateway = $admin->update($gateway, ['environment' => 'TEST', 'credentials' => ['base_url' => self::BASE, 'public_key' => 'pk-live', 'secret_key' => 'sk-live']], $this->admin);
        $this->assertSame('LIVE', $gateway->environment);
        $this->assertFalse($gateway->allow_test_payments);
        $this->assertFalse($gateway->isTestMode());
    }

    public function test_test_connection_reads_not_found_as_connected_and_never_500s_on_a_long_error(): void
    {
        $admin = app(PaymentGatewayAdminService::class);

        // Valid keys: Credo can't find the made-up reference — a pass.
        $this->verifyHttpError = [404, ['status' => 404, 'message' => 'Transaction not found', 'trace' => str_repeat('x', 2000)]];
        $result = $admin->test($this->gateway, $this->admin);
        $this->assertSame('OK', $result['status']);
        $this->assertSame('OK', $this->gateway->fresh()->health_status);

        // Wrong keys: a clear, short reason, saved without overflowing the column.
        $this->verifyHttpError = [401, ['message' => 'Unauthorized', 'detail' => str_repeat('y', 2000)]];
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $this->actingAs($this->admin, 'api')->postJson("/api/v1/payments/gateways/{$this->gateway->id}/test")
            ->assertOk()->assertJsonPath('data.status', 'FAILED');
        $gateway = $this->gateway->fresh();
        $this->assertSame('FAILED', $gateway->health_status);
        $this->assertStringStartsWith('Keys rejected (HTTP 401): Unauthorized', $gateway->health_message);
        $this->assertLessThanOrEqual(255, mb_strlen($gateway->health_message));
    }

    /** Rows the reconcile job could write for a payment — must not grow when nothing changed. */
    private function footprint(Payment $payment): array
    {
        return [
            'logs' => PaymentGatewayLog::query()->where('payment_id', $payment->id)->count(),
            'transactions' => PaymentTransaction::query()->where('payment_id', $payment->id)->count(),
            'status' => $payment->fresh()->status,
        ];
    }

    public function test_the_reconcile_job_writes_only_when_the_gateway_differs_and_repeating_it_changes_nothing(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();

        // Gateway agrees (still in progress): nothing is written at all.
        $before = $this->footprint($payment);
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame($before, $this->footprint($payment));
        $run = PaymentReconcileRun::query()->latest('id')->firstOrFail();
        $this->assertSame('DONE', $run->status);
        $this->assertSame(1, $run->unchanged);
        $this->assertSame(0, $run->changed);

        // Gateway says declined: corrected once to FAILED, then left alone.
        $this->verifyAnswers[$ref] = ['status' => 3, 'statusMessage' => 'Declined by issuer'];
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame('FAILED', $payment->fresh()->status);
        $this->assertSame(1, PaymentReconcileRun::query()->latest('id')->value('changed'));
        $afterFail = $this->footprint($payment);
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame($afterFail, $this->footprint($payment));

        // Gateway now says paid (retried on the same checkout): completed once.
        $this->paid($ref);
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame('COMPLETED', $payment->fresh()->status);
        $this->assertSame('PAID', $this->invoice->fresh()->status);
        $afterPaid = $this->footprint($payment);
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame($afterPaid, $this->footprint($payment));
        $this->assertSame(1, PaymentGatewayLog::query()->where('payment_id', $payment->id)->where('event_type', 'VERIFY_SUCCEEDED')->count());
    }

    public function test_a_completed_payment_the_gateway_calls_failed_is_flagged_once_not_downgraded(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->paid($ref);
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame('COMPLETED', $payment->status);

        $this->verifyAnswers[$ref] = ['status' => 3, 'statusMessage' => 'Transaction failed'];
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $payment->touch(); // keep it inside the "since last run" window
        $this->artisan('payments:reconcile-pending')->assertSuccessful();

        $this->assertSame('COMPLETED', $payment->fresh()->status);
        $this->assertSame(1, PaymentGatewayLog::query()->where('payment_id', $payment->id)->where('event_type', 'RECONCILE_DISCREPANCY')->count());
        $this->assertSame(1, PaymentReconcileRun::query()->latest('id')->value('discrepancies'));
    }

    public function test_the_reconcile_job_expires_an_attempt_abandoned_over_a_day_ago(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        Payment::query()->where('reference_number', $ref)->update(['expires_at' => now()->subDays(2), 'created_at' => now()->subDays(2)]);

        $this->artisan('payments:reconcile-pending')->assertSuccessful();

        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame('FAILED', $payment->status);
        $this->assertSame('EXPIRED', $payment->review_reason);
    }
}
