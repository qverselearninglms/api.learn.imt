<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\MajorProgramGatewayAssignment;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Modules\Fee\Services\PaymentGatewayAdminService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-11-25: Credo's dashboard showed no Service ID for any portal payment
 * (only amount, email and reference were sent). Every payment now carries the
 * fee type's own Service ID, else the Credo gateway's default, plus the
 * payer's name and phone and who-paid-for-what metadata; a Service ID Credo
 * refuses never blocks the payment. Payments can be listed by fee category.
 */
class CredoServiceCodeTest extends TestCase
{
    use DatabaseTransactions;

    private const DEFAULT_CODE = '0013098YA2VG';

    private User $student;

    private User $admin;

    private FeeType $feeType;

    private Invoice $invoice;

    /** @var list<array<string, mixed>> every /transaction/initialize body Credo received */
    private array $sent = [];

    private bool $refuseServiceCode = false;

    protected function setUp(): void
    {
        parent::setUp();
        $u = 'sc'.substr(md5(uniqid('', true)), 0, 8);
        $this->student = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Obi', 'phone_number' => '08031234567', 'password_hash' => bcrypt('x')]);
        $this->admin = User::query()->create(['email' => "a$u@test.local", 'username' => "a$u", 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->feeType = FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 5000, 'is_active' => true]);
        $this->invoice = Invoice::query()->create([
            'user_id' => $this->student->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $this->feeType->id,
            'amount' => 5000, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $this->admin->id,
        ]);

        $gateway = app(PaymentGatewayAdminService::class)->create([
            'provider' => 'credo', 'displayName' => "Credo $u", 'environment' => 'LIVE', 'isEnabled' => true,
            'credentials' => ['public_key' => 'pk', 'secret_key' => 'sk', 'base_url' => 'https://credo.example', 'service_code' => self::DEFAULT_CODE],
        ], $this->admin);
        MajorProgramGatewayAssignment::query()->updateOrCreate(['major_program_id' => null], ['gateway_id' => $gateway->id, 'fallback_gateway_id' => null, 'failover_active' => false]);

        Http::fake(function (HttpRequest $request) {
            if (str_ends_with($request->url(), '/transaction/initialize')) {
                $this->sent[] = $request->data();
                if ($this->refuseServiceCode && isset($request['serviceCode'])) {
                    return Http::response(['status' => 400, 'message' => 'Invalid service code'], 400);
                }

                return Http::response(['data' => ['authorizationUrl' => 'https://pay.example/'.$request['reference'], 'credoReference' => 'CR-'.count($this->sent)]]);
            }

            return Http::response([], 404);
        });
    }

    private function initiate(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->student, 'api')->postJson('/api/v1/fees/payments/initiate', ['invoiceId' => $this->invoice->id, 'amount' => 5000, 'method' => 'GATEWAY']);
    }

    public function test_every_payment_carries_the_default_service_id_the_payer_and_what_it_is_for(): void
    {
        $reference = $this->initiate()->assertCreated()->json('referenceNumber');

        $body = end($this->sent);
        $this->assertSame(self::DEFAULT_CODE, $body['serviceCode']);
        $this->assertSame('Ada', $body['customerFirstName']);
        $this->assertSame('Obi', $body['customerLastName']);
        $this->assertSame('08031234567', $body['customerPhoneNumber']);
        $fields = collect($body['metadata']['customFields'])->pluck('value', 'display_name');
        $this->assertSame($this->feeType->name, $fields['Fee']);
        $this->assertSame('TUITION', $fields['Category']);
        $this->assertSame($this->invoice->invoice_number, $fields['Invoice']);

        $this->assertSame(self::DEFAULT_CODE, Payment::query()->where('reference_number', $reference)->value('gateway_service_code'), 'recorded for reconciliation');
    }

    public function test_a_fee_types_own_service_id_wins_over_the_default(): void
    {
        $this->actingAs($this->admin, 'api')->patchJson("/api/v1/fees/types/{$this->feeType->id}", ['credoServiceCode' => 'TUITION01'])
            ->assertOk()->assertJsonPath('data.credoServiceCode', 'TUITION01');

        $this->initiate()->assertCreated();
        $this->assertSame('TUITION01', end($this->sent)['serviceCode']);
    }

    public function test_a_service_id_credo_refuses_never_blocks_the_payment(): void
    {
        $this->refuseServiceCode = true;

        $reference = $this->initiate()->assertCreated()->json('referenceNumber');

        $this->assertCount(2, $this->sent, 'asked again without the extras');
        $this->assertArrayNotHasKey('serviceCode', end($this->sent));
        $this->assertNull(Payment::query()->where('reference_number', $reference)->value('gateway_service_code'));
    }

    public function test_payments_are_listed_by_category_and_downloadable(): void
    {
        $reference = $this->initiate()->assertCreated()->json('referenceNumber');

        $data = $this->actingAs($this->admin, 'api')->getJson("/api/v1/fees/reports/payments-by-category?status=ALL&feeTypeId={$this->feeType->id}")
            ->assertOk()->json('data');
        $this->assertSame('TUITION', $data['categories'][0]['category']);
        $this->assertSame(1, $data['totals']['payments']);
        $row = $data['rows'][0];
        $this->assertSame($reference, $row['reference']);
        $this->assertSame(self::DEFAULT_CODE, $row['serviceCode']);
        $this->assertSame('Ada Obi', $row['payer']);

        $csv = $this->actingAs($this->admin, 'api')->get("/api/v1/fees/reports/payments-by-category?status=ALL&feeTypeId={$this->feeType->id}&format=csv")
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Service ID', $csv);
        $this->assertStringContainsString($reference, $csv);

        $this->actingAs($this->student, 'api')->getJson('/api/v1/fees/reports/payments-by-category')->assertForbidden();
    }
}
