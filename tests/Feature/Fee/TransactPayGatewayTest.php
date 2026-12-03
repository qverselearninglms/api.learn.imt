<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\GatewayWebhookEvent;
use App\Models\Payment\Invoice;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentGateway;
use App\Models\Payment\PaymentGatewayLog;
use App\Models\Payment\PaymentReconcileRun;
use App\Models\User;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use App\Modules\Fee\Services\TransactPayGatewayClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TransactPay (2026-10-14): hosted checkout through the same pipeline as
 * Credo — Idempotency-Key + attempt reuse, the webhook inbox, re-verify of
 * every (unsigned) webhook, compare-then-write reconcile.
 */
class TransactPayGatewayTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = 'https://tp.example';
    private const PUBLIC = 'PGW-PUBLICKEY-5D9411AB';
    private const SECRET = 'PGW-SECRETKEY-77AA01';

    /** 4096-bit, TransactPay's size — generated once per run (slow). */
    private static mixed $keyPair = null;

    private User $student;
    private User $admin;
    private Invoice $invoice;
    private PaymentGateway $gateway;
    /** @var array<string, array<string, mixed>> reference → verify `data` */
    private array $verifyAnswers = [];
    /** When set, verify answers with this [httpStatus, body] instead. */
    private ?array $verifyHttpError = null;
    /** @var list<array<string, mixed>> decrypted create-order payloads */
    private array $createdOrders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'tp' . substr(md5(uniqid('', true)), 0, 8);
        $this->student = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Obi', 'phone_number' => '08030000000', 'password_hash' => bcrypt('x')]);
        $this->admin = User::query()->create(['email' => "a$u@test.local", 'username' => "a$u", 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $feeType = FeeType::query()->create(['name' => "Fee $u", 'category' => 'TUITION', 'amount' => 5000, 'is_active' => true]);
        $this->invoice = Invoice::query()->create([
            'user_id' => $this->student->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $feeType->id,
            'amount' => 5000, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $this->admin->id,
        ]);

        $this->gateway = app(PaymentGatewayAdminService::class)->create([
            'provider' => 'transactpay', 'displayName' => "TransactPay $u", 'isEnabled' => true,
            'credentials' => ['public_key' => self::PUBLIC, 'secret_key' => self::SECRET, 'encryption_key' => self::encryptionKey(), 'base_url' => self::BASE],
        ], $this->admin);
        MajorProgramGatewayAssignment::query()->updateOrCreate(['major_program_id' => null], ['gateway_id' => $this->gateway->id, 'fallback_gateway_id' => null, 'failover_active' => false]);

        Http::fake(function (HttpRequest $request) {
            if ($request->url() === self::BASE . '/payment/create') {
                openssl_private_decrypt(base64_decode($request['data']), $plain, self::$keyPair, OPENSSL_PKCS1_PADDING);
                $order = json_decode((string) $plain, true);
                $this->createdOrders[] = $order + ['_apiKey' => $request->header('api-key')[0] ?? null];

                return Http::response(['isSuccess' => true, 'message' => 'Order created successfully, please proceed to url', 'redirectUrl' => 'https://payment-link.transactpay.ai/payment/checkout/' . $order['order']['reference']]);
            }
            if ($request->url() === self::BASE . '/payment/order/verify') {
                if ($this->verifyHttpError !== null) {
                    return Http::response($this->verifyHttpError[1], $this->verifyHttpError[0]);
                }
                $data = $this->verifyAnswers[$request['reference']] ?? ['orderReference' => $request['reference'], 'statusId' => 1, 'status' => 'Initiated', 'orderAmount' => 5000];

                return Http::response(['status' => 'success', 'statusCode' => '00', 'message' => 'Order details fetched successfully', 'data' => $data]);
            }

            return Http::response([], 404);
        });
    }

    private static function encryptionKey(): string
    {
        self::$keyPair ??= openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details(self::$keyPair)['rsa'];

        return base64_encode('4096!<RSAKeyValue><Modulus>' . base64_encode($rsa['n']) . '</Modulus><Exponent>' . base64_encode($rsa['e']) . '</Exponent></RSAKeyValue>');
    }

    private function initiate(array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->student, 'api')->withHeaders($headers)
            ->postJson('/api/v1/fees/payments/initiate', ['invoiceId' => $this->invoice->id, 'amount' => 5000, 'method' => 'GATEWAY']);
    }

    private function answer(string $reference, int $statusId, string $status, array $extra = []): void
    {
        $this->verifyAnswers[$reference] = array_merge(['orderReference' => $reference, 'statusId' => $statusId, 'status' => $status, 'orderAmount' => 5000, 'paymentReference' => 'TPR-' . $reference, 'paymentMethod' => 'Card'], $extra);
    }

    private function webhook(string $reference, string $status, int $statusId, string $query = ''): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/fees/payments/webhook/{$this->gateway->id}{$query}", ['data' => ['orderReference' => $reference, 'status' => $status, 'statusId' => $statusId, 'totalAmountCharged' => 5100, 'customer' => ['emailAddress' => $this->student->email]]]);
    }

    public function test_initiating_creates_an_encrypted_order_for_our_reference_and_reuses_it_on_retry(): void
    {
        $first = $this->initiate(['Idempotency-Key' => 'tp-key-0001'])->assertCreated();
        $ref = $first->json('referenceNumber');
        $this->assertSame("https://payment-link.transactpay.ai/payment/checkout/{$ref}", $first->json('checkoutUrl'));

        $order = $this->createdOrders[0];
        $this->assertSame(self::PUBLIC, $order['_apiKey']);
        $this->assertSame(5000, $order['order']['amount']);
        $this->assertSame($ref, $order['order']['reference']);
        $this->assertSame('NGN', $order['order']['currency']);
        $this->assertSame('08030000000', $order['customer']['mobile']);
        $this->assertStringEndsWith("/payments/callback/{$ref}", $order['payment']['RedirectUrl']);

        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame('transactpay', $payment->gateway);
        $this->assertSame($ref, $payment->gateway_transaction_id);

        // A retry while the attempt is open gets the same link; no second order.
        $this->initiate()->assertCreated()->assertJsonPath('referenceNumber', $ref);
        $this->assertCount(1, $this->createdOrders);
    }

    public function test_verify_maps_every_transactpay_status_and_never_settles_on_another_order(): void
    {
        $client = new TransactPayGatewayClient($this->gateway->fresh('credentials'));
        foreach ([1 => 'pending', 2 => 'pending', 3 => 'pending', 7 => 'pending', 4 => 'failed', 5 => 'success', 6 => 'reversed'] as $statusId => $expected) {
            $this->answer('REF-X', $statusId, "S$statusId");
            $this->assertSame($expected, $client->verifyTransaction('REF-X')['status'], "statusId $statusId");
        }

        // A "successful" answer for a different order reference is not ours.
        $this->verifyAnswers['REF-Y'] = ['orderReference' => 'SOMEONE-ELSE', 'statusId' => 5, 'status' => 'Successful', 'orderAmount' => 5000];
        $this->assertSame('pending', $client->verifyTransaction('REF-Y')['status']);

        // Fee passed to the payer is stripped when only the charged total is given.
        $this->verifyAnswers['REF-Z'] = ['orderReference' => 'REF-Z', 'statusId' => 5, 'status' => 'Successful', 'totalAmountCharged' => 5100, 'customerFee' => 100];
        $this->assertSame(5000.0, $client->verifyTransaction('REF-Z')['amount']);

        // A rejected key is a gateway error, never a payment failure.
        $this->verifyHttpError = [200, ['status' => 'failed', 'statusCode' => '401', 'message' => 'Invalid SECRET key. Please check and try again']];
        try {
            $client->verifyTransaction('REF-X');
            $this->fail('Expected a GatewayHttpException');
        } catch (GatewayHttpException $e) {
            $this->assertTrue($e->isAuthFailure());
        }
    }

    public function test_a_successful_webhook_is_re_verified_settled_once_and_redeliveries_change_nothing(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->answer($ref, 5, 'Successful');

        $this->webhook($ref, 'Successful', 5)->assertOk()->assertJsonPath('status', 'COMPLETED');
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame('COMPLETED', $payment->status);
        $this->assertSame('webhook', $payment->verified_via);
        $this->assertSame($ref, $payment->gateway_transaction_id); // never overwritten by TransactPay's own id
        $this->assertSame('PAID', $this->invoice->fresh()->status);

        $this->webhook($ref, 'Successful', 5)->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1, PaymentGatewayLog::query()->where('payment_id', $payment->id)->where('event_type', 'VERIFY_SUCCEEDED')->count());
        $this->assertSame(1, GatewayWebhookEvent::query()->where('gateway', 'transactpay')->where('transaction_ref', $ref)->count());
    }

    public function test_a_forged_webhook_body_cannot_mark_a_payment_paid(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        // The body claims success; TransactPay itself still says Initiated.
        $this->webhook($ref, 'Successful', 5)->assertOk();

        $this->assertSame('PENDING', Payment::query()->where('reference_number', $ref)->value('status'));
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
    }

    public function test_the_webhook_secret_gate_unknown_orders_outages_and_the_test_ping(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->answer($ref, 5, 'Successful');
        app(PaymentGatewayAdminService::class)->update($this->gateway, ['credentials' => ['webhook_secret' => 's3cret']], $this->admin);

        $this->webhook($ref, 'Successful', 5)->assertUnauthorized();
        $this->webhook($ref, 'Successful', 5, '?secret=wrong')->assertUnauthorized();
        $this->assertSame('PENDING', Payment::query()->where('reference_number', $ref)->value('status'));

        // TransactPay can't be reached: 503 so it redelivers; the inbox keeps it FAILED for the reconcile job.
        $this->verifyHttpError = [500, ['error' => ['code' => 500, 'message' => 'Internal Server Error']]];
        $this->webhook($ref, 'Successful', 5, '?secret=s3cret')->assertStatus(503);
        $this->assertSame('FAILED', GatewayWebhookEvent::query()->where('transaction_ref', $ref)->value('status'));

        // Back up: the redelivery settles it.
        $this->verifyHttpError = null;
        $this->webhook($ref, 'Successful', 5, '?secret=s3cret')->assertOk()->assertJsonPath('status', 'COMPLETED');

        // An order this portal never created: acknowledged, ignored.
        $this->webhook('NOT-OURS-123', 'Successful', 5, '?secret=s3cret')->assertOk()->assertJsonPath('result', 'ignored');

        $this->postJson("/api/v1/fees/payments/webhook/{$this->gateway->id}?secret=s3cret", ['notify' => 'test_assess'])->assertOk();
        $this->assertTrue(PaymentGatewayLog::query()->where('event_type', 'WEBHOOK_TEST')->exists());
    }

    public function test_the_shared_webhook_url_recognises_transactpay(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->answer($ref, 5, 'Successful');

        $this->postJson('/api/v1/fees/payments/webhook', ['data' => ['orderReference' => $ref . '?order_payment_reference=TPR-1', 'status' => 'Successful', 'statusId' => 5]])
            ->assertOk()->assertJsonPath('status', 'COMPLETED');
    }

    public function test_reconcile_settles_a_missed_payment_reverses_once_and_is_idempotent(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();

        // No webhook ever came; the payer paid.
        $this->answer($ref, 5, 'Successful');
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame('COMPLETED', $payment->fresh()->status);

        // TransactPay later reverses it: reversed once, then left alone.
        $this->answer($ref, 6, 'Reversed');
        $payment->touch();
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame('REVERSED', $payment->fresh()->status);
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
        $logs = PaymentGatewayLog::query()->where('payment_id', $payment->id)->count();
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame($logs, PaymentGatewayLog::query()->where('payment_id', $payment->id)->count());
        $this->assertSame('DONE', PaymentReconcileRun::query()->latest('id')->value('status'));
    }

    public function test_an_underpaid_live_payment_is_held_for_review(): void
    {
        $ref = $this->initiate()->json('referenceNumber');
        $this->answer($ref, 5, 'Successful', ['orderAmount' => 3000]);

        $this->webhook($ref, 'Successful', 5)->assertOk();
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame('REVIEW', $payment->status);
        $this->assertSame('AMOUNT_MISMATCH', $payment->review_reason);
        $this->assertSame('PENDING', $this->invoice->fresh()->status);
    }

    public function test_test_keys_put_the_gateway_in_test_mode_and_live_keys_take_it_out(): void
    {
        $admin = app(PaymentGatewayAdminService::class);
        $this->app['env'] = 'production';

        $gateway = $admin->update($this->gateway, ['credentials' => ['public_key' => 'PGW-PUBLICKEY-TEST-1', 'secret_key' => 'PGW-SECRETKEY-TEST-1']], $this->admin);
        $this->assertSame('TEST', $gateway->environment);
        $this->assertTrue($gateway->isTestMode());
        $this->initiate()->assertStatus(503)->assertJsonPath('code', 'GATEWAY_IN_TEST_MODE');

        $gateway = $admin->update($gateway, ['allowTestPayments' => true], $this->admin);
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');
        $this->assertTrue((bool) Payment::query()->where('reference_number', $ref)->value('is_test_mode'));

        $gateway = $admin->update($gateway, ['credentials' => ['public_key' => self::PUBLIC, 'secret_key' => self::SECRET]], $this->admin);
        $this->assertSame('LIVE', $gateway->environment);
        $this->assertFalse($gateway->allow_test_payments);
    }

    /** Production 2026-10-27 (PAY-2026-000004-SUB7S0): a declined card must say it was declined, everywhere. */
    public function test_a_declined_card_payment_records_and_shows_the_gateway_reason(): void
    {
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');
        $declined = 'Transaction failed: card was declined, please try with another card';
        $this->answer($ref, 4, 'Failed', [
            'paymentResponseCode' => 'PG04', 'paymentResponseMessage' => $declined,
            'orderPayments' => [['statusId' => 4, 'responseCode' => 'PG04', 'responseMessage' => $declined]],
        ]);

        $this->get("/api/v1/fees/payments/callback/{$ref}")->assertRedirect();

        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $this->assertSame(['FAILED', 'PG04', $declined], [$payment->status, $payment->gateway_response_code, $payment->gateway_response_message]);
        $this->assertSame($declined, PaymentGatewayLog::query()->where('payment_id', $payment->id)->where('event_type', 'VERIFY_FAILED')->value('message'));

        $status = $this->actingAs($this->student, 'api')->getJson("/api/v1/fees/payments/{$ref}/status")->assertOk();
        $this->assertSame('PG04', $status->json('gatewayResponseCode'));
        $this->assertSame("The payment didn't go through. {$declined}.", $status->json('outcomeMessage'));

        // Still processing: the payer sees the gateway's wording, the payment stays open.
        $ref2 = Payment::query()->create($payment->only(['invoice_id', 'amount', 'method', 'gateway', 'gateway_id']) + ['reference_number' => 'PAY-T-' . uniqid(), 'status' => 'PENDING'])->reference_number;
        $this->answer($ref2, 7, 'Processing');
        $this->actingAs($this->student, 'api')->postJson("/api/v1/fees/payments/verify/{$ref2}")->assertOk()
            ->assertJsonPath('status', 'PENDING')
            ->assertJsonPath('outcomeMessage', 'Waiting for the payment gateway to confirm this payment. Nothing has been applied to your fees yet. Gateway status: Processing.');
    }

    public function test_the_backfill_migration_fills_old_payments_from_their_logged_gateway_answer(): void
    {
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');
        $payment = Payment::query()->where('reference_number', $ref)->firstOrFail();
        $payment->update(['status' => 'FAILED']);
        PaymentGatewayLog::record(['payment_id' => $payment->id, 'gateway' => 'transactpay', 'event_type' => 'VERIFY_FAILED', 'source' => 'redirect', 'reference_number' => $ref, 'payload' => ['statusId' => 4, 'status' => 'Failed', 'paymentResponseCode' => 'PG04', 'paymentResponseMessage' => 'card was declined']]);

        $migration = require database_path('migrations/2026_10_27_000001_add_gateway_response_to_payments.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(['PG04', 'card was declined'], [$payment->fresh()->gateway_response_code, $payment->fresh()->gateway_response_message]);
    }

    /** Production 2026-10-27: a live card payment still processing came back as "failed". */
    public function test_the_browser_return_says_pending_not_failed_while_the_gateway_is_still_processing(): void
    {
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');

        $this->answer($ref, 7, 'Processing');
        $location = $this->get("/api/v1/fees/payments/callback/{$ref}")->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('status=pending', $location);
        $this->assertSame('PENDING', Payment::query()->where('reference_number', $ref)->value('status'));

        $this->verifyHttpError = [503, ['message' => 'down']];
        $this->assertStringContainsString('status=pending', $this->get("/api/v1/fees/payments/callback/{$ref}")->headers->get('Location'));
        $this->verifyHttpError = null;

        $this->answer($ref, 4, 'Failed');
        $this->assertStringContainsString('status=failed', $this->get("/api/v1/fees/payments/callback/{$ref}")->headers->get('Location'));
    }

    /** 2026-10-27: every gateway can be deleted, even the default; its pending payments still settle. */
    public function test_the_default_gateway_can_be_deleted_and_its_pending_payment_still_settles(): void
    {
        $ref = $this->initiate()->assertCreated()->json('referenceNumber');

        app(PaymentGatewayAdminService::class)->delete($this->gateway, $this->admin);

        $this->assertSoftDeleted('payment_gateways', ['id' => $this->gateway->id]);
        $this->assertNull(MajorProgramGatewayAssignment::query()->whereNull('major_program_id')->value('gateway_id'));
        $this->assertDatabaseHas('gateway_assignment_history', ['major_program_id' => null, 'from_gateway_id' => $this->gateway->id, 'to_gateway_id' => null]);

        $this->answer($ref, 5, 'Successful');
        $this->artisan('payments:reconcile-pending')->assertSuccessful();
        $this->assertSame('COMPLETED', Payment::query()->where('reference_number', $ref)->value('status'));
    }

    public function test_test_connection_passes_with_valid_keys_and_explains_rejected_ones(): void
    {
        $admin = app(PaymentGatewayAdminService::class);
        $this->assertSame('OK', $admin->test($this->gateway, $this->admin)['status']);

        $this->verifyHttpError = [401, ['status' => 'failed', 'statusCode' => '401', 'message' => 'Invalid SECRET key. Please check and try again']];
        $result = $admin->test($this->gateway, $this->admin);
        $this->assertSame('FAILED', $result['status']);
        $this->assertStringStartsWith('Keys rejected (HTTP 401): Invalid SECRET key', $result['message']);
    }
}
