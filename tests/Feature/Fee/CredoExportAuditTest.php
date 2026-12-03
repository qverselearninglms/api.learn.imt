<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-25: Credo's transactions export (CSV) matched against the
 * portal's payments on Payment Checks: confirmed, missing on the portal
 * (Add / Skip), on the portal but not on Credo (Keep / Delete), and the rest
 * flagged with why. Dates are in 2031 so nothing else in the database falls
 * inside the export's period.
 */
class CredoExportAuditTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $sa;

    private User $ada;   // in Credo, missing on the portal (matched by email)

    private User $bob;   // in Credo and on the portal (confirmed)

    private User $cy;    // in Credo, missing on the portal (matched by phone)

    private int $adaInvoice;

    private int $portalOnly;

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'ce'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa$u", 'super_admin');
        $this->ada = $this->user("ada$u", 'student', ['first_name' => 'Ada', 'last_name' => "Obi$u"]);
        $this->bob = $this->user("bob$u", 'student', ['first_name' => 'Bob', 'last_name' => "Eze$u"]);
        $this->cy = $this->user("cy$u", 'student', ['first_name' => 'Cy', 'last_name' => "Ani$u", 'phone_number' => '0803'.substr((string) random_int(1000000, 9999999), 0, 7)]);

        $fee = FeeType::query()->create(['name' => "Acceptance $u", 'category' => 'ACCEPTANCE', 'amount' => 30000, 'is_active' => true]);
        $this->adaInvoice = $this->invoice($this->ada, $fee->id, 30000);
        $this->invoice($this->cy, $fee->id, 30000);
        $bobInvoice = $this->invoice($this->bob, $fee->id, 30000);
        $this->payment($bobInvoice, 30000, "PAYB$u", "TRB$u", '2031-01-06 10:00:00');
        // On the portal as a Credo payment, but not in the export.
        $this->portalOnly = $this->payment($this->invoice($this->bob, $fee->id, 10000), 10000, "ONLY$u", "TRONLY$u", '2031-01-07 10:00:00');
    }

    private function user(string $name, string $role, array $extra = []): User
    {
        $user = User::query()->create($extra + ['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user->fresh();
    }

    private function invoice(User $user, int $feeTypeId, float $amount): int
    {
        return Invoice::query()->create(['user_id' => $user->id, 'invoice_number' => 'INV-'.$user->id.'-'.random_int(1, 999999), 'fee_type_id' => $feeTypeId,
            'amount' => $amount, 'amount_paid' => 0, 'due_date' => now()->addWeek(), 'status' => 'PENDING', 'issued_by' => $this->sa->id])->id;
    }

    private function payment(int $invoiceId, float $amount, string $ref, string $trans, string $paidAt): int
    {
        return Payment::query()->create(['invoice_id' => $invoiceId, 'amount' => $amount, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => $ref,
            'gateway_transaction_id' => $trans, 'status' => 'COMPLETED', 'paid_at' => $paidAt, 'is_test_mode' => false])->id;
    }

    private function csv(): UploadedFile
    {
        $u = $this->u;
        $lines = [
            'DATE,PAYMENT REFERENCE,TRANSACTION REFERENCE,CRN,DEBITED AMOUNT,FEE AMOUNT,SETTLED AMOUNT,STATUS,CUSTOMER NAME,CUSTOMER EMAIL,SERVICE CODE,SERVICE NAME,CUSTOMER PHONE,PAYMENT METHOD,ATTEMPT COUNT',
            "1/5/2031 9:15,PAYA$u,TRA$u,1,30450,450,30000,Successful,Ada Obi$u,ada$u@test.local,0013098YA2VG,Esut Odl,,Bank Transfer,0",
            "1/6/2031 10:00,PAYB$u,TRB$u,2,30450,450,30000,Successful,Bob Eze$u,bob$u@test.local,,,,Card,1",
            "1/8/2031 11:00,PAYC$u,TRC$u,3,30450,450,30000,Successful,Cy Ani$u,someone-else$u@test.local,,,{$this->cy->phone_number},Card,1",
            "1/8/2031 12:00,PAYP$u,TRP$u,4,30450,450,30000,Pending,Ada Obi$u,ada$u@test.local,,,,Card,2",
            "1/9/2031 13:00,PAYN$u,TRN$u,5,30450,450,30000,Successful,Nobody Known$u,nobody$u@test.local,,,9.07373E+11,Card,1",
            "1/9/2031 13:00,PAYN$u,TRN$u,5,30450,450,30000,Successful,Nobody Known$u,nobody$u@test.local,,,9.07373E+11,Card,1",
        ];

        return UploadedFile::fake()->createWithContent('credo-export.csv', implode("\n", $lines)."\n");
    }

    private function upload(): array
    {
        return $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/credo-export', ['file' => $this->csv()], ['Accept' => 'application/json'])
            ->assertOk()->json('data.plan');
    }

    public function test_the_export_is_sorted_into_confirmed_missing_not_on_credo_and_flagged(): void
    {
        $u = $this->u;
        $plan = $this->upload();

        $this->assertSame(["TRB$u"], array_column($plan['confirmed'], 'transRef'));
        $missing = collect($plan['missing'])->keyBy('transRef');
        $this->assertSame($this->ada->id, $missing["TRA$u"]['person']['id']);
        $this->assertSame('email', $missing["TRA$u"]['person']['matchedBy']);
        $this->assertSame($this->cy->id, $missing["TRC$u"]['person']['id']);
        $this->assertSame('phone number', $missing["TRC$u"]['person']['matchedBy']);
        $this->assertSame($this->adaInvoice, $missing["TRA$u"]['invoices'][0]['id']);
        $this->assertTrue($missing["TRA$u"]['invoices'][0]['suggested']);

        $this->assertSame([$this->portalOnly], array_column(array_column($plan['notOnCredo'], 'payment'), 'id'));

        $reasons = collect($plan['other'])->pluck('reason', 'transRef');
        $this->assertSame('NOT_PAID', $reasons["TRP$u"]);
        $this->assertSame('NO_PERSON', collect($plan['other'])->firstWhere('reason', 'NO_PERSON')['reason']);
        $this->assertTrue(collect($plan['other'])->contains('reason', 'REPEATED_LINE'));
        $this->assertStringContainsString('spoilt', collect($plan['other'])->firstWhere('reason', 'NO_PERSON')['explanation']);

        $this->assertSame(0, Payment::query()->where('reference_number', "PAYA$u")->count(), 'uploading changes nothing');
    }

    public function test_a_missing_payment_is_added_with_credos_date_and_another_skipped(): void
    {
        $u = $this->u;
        $this->upload();

        $res = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/add', ['items' => [['transRef' => "TRA$u", 'invoiceId' => $this->adaInvoice]]])
            ->assertOk()->json('data');
        $this->assertSame(1, $res['added']);
        $p = Payment::query()->where('reference_number', "PAYA$u")->first();
        $this->assertSame('COMPLETED', $p->status);
        $this->assertSame("TRA$u", $p->gateway_transaction_id);
        $this->assertSame('2031-01-05', $p->paid_at->toDateString());
        $this->assertEquals(30000, (float) $p->amount);
        $this->assertSame('PAID', DB::table('invoices')->where('id', $this->adaInvoice)->value('status'));
        $this->assertContains("TRA$u", array_column($res['state']['plan']['confirmed'], 'transRef'), 'now confirmed');

        // Someone else's invoice is refused.
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/add', ['items' => [['transRef' => "TRC$u", 'invoiceId' => $this->adaInvoice]]])
            ->assertOk()->assertJsonPath('data.added', 0);

        $state = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/skip', ['transRefs' => ["TRC$u"]])->assertOk()->json('data.state.plan');
        $this->assertSame('SKIP', collect($state['missing'])->firstWhere('transRef', "TRC$u")['decision']['action']);
        $this->assertSame(0, $state['summary']['missing']);
    }

    public function test_an_old_unpriced_invoice_is_suggested_and_a_fee_type_makes_a_new_invoice(): void
    {
        $u = $this->u;
        $app = FeeType::query()->create(['name' => "Application $u", 'category' => 'APPLICATION', 'amount' => 10000, 'is_active' => true]);
        // Dee: the old portal marked the application fee paid, amount never recorded (₦0).
        $dee = $this->user("dee$u", 'student', ['first_name' => 'Dee', 'last_name' => "Uzo$u"]);
        $deeInvoice = Invoice::query()->create(['user_id' => $dee->id, 'invoice_number' => "LEG-$u", 'fee_type_id' => $app->id,
            'amount' => 0, 'amount_paid' => 0, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $this->sa->id])->id;
        $this->invoice($dee, FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true])->id, 195000);
        // Eve: no invoice at all.
        $eve = $this->user("eve$u", 'student', ['first_name' => 'Eve', 'last_name' => "Nwa$u"]);

        $lines = [
            'DATE,PAYMENT REFERENCE,TRANSACTION REFERENCE,CRN,DEBITED AMOUNT,FEE AMOUNT,SETTLED AMOUNT,STATUS,CUSTOMER NAME,CUSTOMER EMAIL,SERVICE CODE,SERVICE NAME,CUSTOMER PHONE,PAYMENT METHOD,ATTEMPT COUNT',
            "6/8/2024 12:08,PAYD$u,TRD$u,1,10150,150,10000,Successful,Dee Uzo$u,dee$u@test.local,,,,Card,1",
            "6/9/2024 12:08,PAYE$u,TRE$u,2,10150,150,10000,Successful,Eve Nwa$u,eve$u@test.local,,,,Card,1",
        ];
        $plan = $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/credo-export',
            ['file' => UploadedFile::fake()->createWithContent('credo-export.csv', implode("\n", $lines)."\n")], ['Accept' => 'application/json'])
            ->assertOk()->json('data.plan');
        $missing = collect($plan['missing'])->keyBy('transRef');

        $d = $missing["TRD$u"];
        $this->assertSame($deeInvoice, $d['invoices'][0]['id'], 'the unpriced application invoice comes first for ₦10,000');
        $this->assertTrue($d['invoices'][0]['suggested']);
        $this->assertTrue($d['invoices'][0]['amountUnknown']);
        $this->assertFalse(collect($d['feeTypes'])->contains('id', $app->id), 'no new invoice offered for a fee they already have');

        $e = $missing["TRE$u"];
        $this->assertSame([], $e['invoices']);
        $this->assertTrue(collect($e['feeTypes'])->contains('id', $app->id));

        $res = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/add', ['items' => [
            ['transRef' => "TRD$u", 'invoiceId' => $deeInvoice],
            ['transRef' => "TRE$u", 'feeTypeId' => $app->id],
        ]])->assertOk()->json('data');
        $this->assertSame(2, $res['added'], json_encode($res['errors']));

        $this->assertEquals(10000, (float) DB::table('invoices')->where('id', $deeInvoice)->value('amount'), 'the receipt gives the old invoice its amount');
        $this->assertSame('PAID', DB::table('invoices')->where('id', $deeInvoice)->value('status'));

        $eveInvoice = DB::table('invoices')->where('user_id', $eve->id)->first();
        $this->assertSame($app->id, (int) $eveInvoice->fee_type_id);
        $this->assertEquals(10000, (float) $eveInvoice->amount);
        $this->assertSame('PAID', $eveInvoice->status);
        $this->assertSame((int) $eveInvoice->id, (int) Payment::query()->where('reference_number', "PAYE$u")->value('invoice_id'));
    }

    public function test_the_admin_can_choose_the_session_before_adding(): void
    {
        $u = $this->u;
        $this->upload();
        $session = \App\Models\Academic\AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => '2045-01-01', 'end_date' => '2045-12-31', 'is_active' => false]);

        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/add', ['items' => [['transRef' => "TRA$u", 'invoiceId' => $this->adaInvoice, 'sessionId' => $session->id]]])
            ->assertOk()->assertJsonPath('data.added', 1);
        $p = Payment::query()->where('reference_number', "PAYA$u")->first();
        $this->assertSame($session->id, (int) $p->session_id);
        $this->assertSame('ADMIN', $p->session_source);

        // The payments list filters by the payment's own session.
        $this->assertContains($p->id, collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payments?sessionId='.$session->id)->assertOk()->json('data'))->pluck('id')->all());

        // Payments search finds it by the payer's name and email.
        foreach (["Ada Obi$u", "ada$u@test.local"] as $term) {
            $ids = collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payments?search='.urlencode($term))->assertOk()->json('data'))->pluck('id');
            $this->assertContains($p->id, $ids->all(), $term);
        }
    }

    public function test_a_portal_payment_not_on_credo_is_kept_or_deleted(): void
    {
        $this->upload();

        $state = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/keep', ['paymentIds' => [$this->portalOnly]])->assertOk()->json('data.state.plan');
        $this->assertSame('KEEP', $state['notOnCredo'][0]['decision']['action']);

        $res = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/delete', ['paymentIds' => [$this->portalOnly]])->assertOk()->json('data');
        $this->assertSame(1, $res['deleted']);
        $this->assertNull(Payment::query()->find($this->portalOnly));
        $this->assertSame([], $res['state']['plan']['notOnCredo']);

        // A payment not on the list can't be deleted here; a student can't use any of it.
        $bobPayment = Payment::query()->where('reference_number', "PAYB{$this->u}")->value('id');
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/credo-export/delete', ['paymentIds' => [$bobPayment]])->assertOk()->assertJsonPath('data.deleted', 0);
        $this->assertNotNull(Payment::query()->find($bobPayment));
        $this->actingAs($this->ada, 'api')->getJson('/api/v1/fees/payment-checks/credo-export')->assertForbidden();
    }

    public function test_a_file_that_is_not_a_credo_export_is_refused(): void
    {
        $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/credo-export', ['file' => UploadedFile::fake()->createWithContent('x.csv', "a,b\n1,2\n")], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    /**
     * 2026-12-03: a Credo payment no portal user matches is held as
     * unassigned, then assigned to a person once it's known whose it is.
     */
    public function test_a_payment_with_no_person_is_held_unassigned_then_assigned(): void
    {
        $this->upload();
        $base = '/api/v1/fees/payment-checks/unassigned';

        $this->actingAs($this->sa, 'api')->postJson("$base/from-credo-export")->assertOk()->assertJsonPath('data.recorded', 1);
        $this->actingAs($this->sa, 'api')->postJson("$base/from-credo-export")->assertOk()->assertJsonPath('data.recorded', 0);
        $row = collect($this->actingAs($this->sa, 'api')->getJson("$base?status=UNASSIGNED")->assertOk()->json('data'))->firstWhere('transactionRef', "TRN{$this->u}");
        $this->assertNotNull($row);
        $this->assertSame(['UNASSIGNED', '30000.00', null], [$row['status'], $row['amount'], $row['assignedTo']]);
        $this->assertFalse(Payment::query()->where('gateway_transaction_id', "TRN{$this->u}")->exists(), 'not a payment of anyone yet');

        $options = $this->actingAs($this->sa, 'api')->getJson("$base/{$row['id']}/options?userId={$this->ada->id}")->assertOk()->json('data');
        $this->assertContains($this->adaInvoice, array_column($options['invoices'], 'id'));

        $this->actingAs($this->sa, 'api')->postJson("$base/{$row['id']}/assign", ['userId' => $this->ada->id, 'invoiceId' => $this->bob->id * 1000])->assertStatus(422);
        $res = $this->actingAs($this->sa, 'api')->postJson("$base/{$row['id']}/assign", ['userId' => $this->ada->id, 'invoiceId' => $this->adaInvoice, 'note' => 'Paid by her uncle'])
            ->assertOk()->assertJsonPath('data.status', 'ASSIGNED')->assertJsonPath('data.assignedTo.id', $this->ada->id)->json('data');

        $payment = Payment::query()->findOrFail($res['paymentId']);
        $this->assertSame([$this->adaInvoice, 'COMPLETED', 'credo', "TRN{$this->u}"], [(int) $payment->invoice_id, $payment->status, $payment->gateway, $payment->gateway_transaction_id]);
        $this->actingAs($this->sa, 'api')->postJson("$base/{$row['id']}/assign", ['userId' => $this->ada->id, 'invoiceId' => $this->adaInvoice])->assertStatus(422);

        $this->actingAs($this->ada, 'api')->getJson($base)->assertForbidden();
    }
}
