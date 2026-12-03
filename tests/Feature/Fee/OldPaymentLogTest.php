<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-19: the old portal's payment_logs export, uploaded on Payment
 * Checks, matched receipt by receipt and applied. Shapes taken from the real
 * export: repeated log lines, pending attempts, a mangled session label, one
 * reference logged for two people.
 */
class OldPaymentLogTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;
    private User $sa;
    private int $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = 'ol' . substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa{$this->u}", 'super_admin');
        $this->base = random_int(100000, 900000);
    }

    private function user(string $name, string $role = 'student'): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => ucfirst($name), 'last_name' => 'Test', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    /** Old applicant id $old was migrated as $user. */
    private function migrated(int $old, User $user): void
    {
        DB::table('legacy_id_map')->insert(['legacy_table' => 'application_payments', 'legacy_id' => (string) $old, 'entity' => 'user', 'new_table' => 'users', 'new_id' => $user->id, 'created_at' => now()]);
    }

    private function feeType(string $category, float $amount): int
    {
        return DB::table('fee_types')->insertGetId(['name' => "$category {$this->u}", 'amount' => $amount, 'category' => $category, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A migrated invoice, registered under the migration's invoice key. */
    private function invoice(User $user, string $category, ?string $session, float $amount, array $payments): int
    {
        $id = DB::table('invoices')->insertGetId(['user_id' => $user->id, 'fee_type_id' => $this->feeType($category, $amount), 'invoice_number' => 'LEG-' . $user->id . '-' . substr($category, 0, 3) . '-' . random_int(1, 99999), 'amount' => $amount, 'amount_paid' => array_sum(array_column($payments, 'amount')), 'status' => 'PAID', 'due_date' => now(), 'issued_by' => $this->sa->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('legacy_id_map')->insert(['legacy_table' => 'invoice_key', 'legacy_id' => "{$user->id}:$category:" . ($session ?? '-'), 'entity' => 'invoice', 'new_table' => 'invoices', 'new_id' => $id, 'created_at' => now()]);
        foreach ($payments as $p) {
            DB::table('payments')->insert($p + ['invoice_id' => $id, 'status' => 'COMPLETED', 'is_test_mode' => false, 'paid_at' => now(), 'verified_via' => 'LEGACY_IMPORT', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function file(array $rows): UploadedFile
    {
        $values = implode(",\n", array_map(fn ($r) => "({$r[0]}, {$r[1]}, '{$r[2]}', {$r[3]}, '{$r[4]}', '{$r[5]}', '', " . ($r[6] === null ? 'NULL' : "'{$r[6]}'") . ", NULL, '2026-01-10 10:00:00', '2026-01-10 10:00:00', NULL)", $rows));
        $sql = "-- phpMyAdmin SQL Dump\nCREATE TABLE `payment_logs` (\n  `id` bigint(20) UNSIGNED NOT NULL,\n  `user_id` bigint(20) UNSIGNED NOT NULL,\n  `payment_type` varchar(255) NOT NULL,\n  `amount` int(11) NOT NULL,\n  `reference` varchar(255) NOT NULL,\n  `status` varchar(255) NOT NULL,\n  `mode` enum('FULL','INSTALLMENT') DEFAULT NULL,\n  `academic_session` varchar(100) DEFAULT NULL,\n  `academic_semester` varchar(100) DEFAULT NULL,\n  `created_at` timestamp NULL DEFAULT NULL,\n  `updated_at` timestamp NULL DEFAULT NULL,\n  `deleted_at` timestamp NULL DEFAULT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n\n"
            . "INSERT INTO `payment_logs` (`id`, `user_id`, `payment_type`, `amount`, `reference`, `status`, `mode`, `academic_session`, `academic_semester`, `created_at`, `updated_at`, `deleted_at`) VALUES\n$values;\nCOMMIT;\n";

        return UploadedFile::fake()->createWithContent('payment_logs.sql', $sql);
    }

    public function test_the_old_payment_log_is_matched_receipt_by_receipt_and_applied_once(): void
    {
        $u = $this->u;
        $b = $this->base;
        $ada = $this->user("ada$u");
        $bob = $this->user("bob$u");
        $cy = $this->user("cy$u");
        $di = $this->user("di$u");
        $this->migrated($b + 1, $ada);
        $this->migrated($b + 2, $bob);
        $this->migrated($b + 3, $cy);
        $this->migrated($b + 4, $di);
        $this->feeType('APPLICATION', 10000);

        // Ada: acceptance credited from the old "paid" flag only (no receipt).
        $acc = $this->invoice($ada, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-a1"]]);
        // Ada: 2025/2026 tuition, one receipt known, the other half unproven.
        $tui = $this->invoice($ada, 'TUITION', '2025/2026', 195000, [
            ['amount' => 97500, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "TUI1$u", 'gateway_transaction_id' => "TUI1$u"],
            ['amount' => 97500, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-a2"],
        ]);
        // Ada: application fee paid, with its receipt.
        $this->invoice($ada, 'APPLICATION', null, 10000, [['amount' => 10000, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "APPX$u", 'gateway_transaction_id' => "APPX$u"]]);

        $file = $this->file([
            [$b + 10, $b + 1, 'Acceptance Fee Payment', 30000, "ACC1$u", 'Paid', null],
            [$b + 11, $b + 1, 'Acceptance Fee Payment', 30000, "ACC1$u", 'Paid', null],          // logged twice
            [$b + 12, $b + 1, 'Tuition Fee Payment', 97500, "TUI1$u", 'Paid', '2025/2026'],      // already recorded
            [$b + 13, $b + 1, 'Tuition Fee Payment', 97500, "TUI3$u", 'Pending', '2025/2026'],   // unfinished attempt
            [$b + 14, $b + 1, 'Tuition Fee Payment', 97500, "TUI2$u", 'Paid', '2025/2F2026'],    // mangled session label
            [$b + 15, $b + 1, 'Application Fee', 10000, "APPY$u", 'Paid', '2024-2025'],          // a second application fee
            [$b + 16, $b + 2, 'Application Fee', 10000, "APP2$u", 'Paid', '2024-2025'],          // Bob: nothing credited yet
            [$b + 17, $b + 3, 'Application Fee', 10000, "SHR$u", 'Paid', '2024-2025'],           // one reference, two people
            [$b + 18, $b + 4, 'Application Fee', 10000, "SHR$u", 'Paid', '2024-2025'],
            [$b + 19, $b + 5, 'Application Fee', 10000, "NOP$u", 'Paid', '2024-2025'],           // never migrated
        ]);

        $plan = $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()->json('data.plan');
        $by = collect($plan['receipts'])->keyBy('reference');
        $this->assertSame('REPLACES_ADJUSTMENT', $by["ACC1$u"]['outcome']);
        $this->assertSame('RECORDED', $by["TUI1$u"]['outcome']);
        $this->assertSame('REPLACES_ADJUSTMENT', $by["TUI2$u"]['outcome']);
        $this->assertSame('2025/2026', $by["TUI2$u"]['session']);
        $this->assertSame('ALREADY_PAID', $by["APPY$u"]['outcome']);
        $this->assertSame('NEW_INVOICE', $by["APP2$u"]['outcome']);
        $this->assertSame('SHARED_REFERENCE', $by["SHR$u"]['outcome']);
        $this->assertSame('NO_PERSON', $by["NOP$u"]['outcome']);
        $this->assertSame(3, $plan['summary']['toApply']);
        $this->assertCount(2, $plan['ignored'], 'the repeated line and the pending attempt');
        $this->assertSame(0, DB::table('payments')->where('gateway_transaction_id', "ACC1$u")->count(), 'uploading writes nothing');

        $upload = DB::table('legacy_payment_log_uploads')->max('id');
        $after = $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk()->json('data');
        $this->assertSame(3, $after['upload']['lastResult']['applied']);

        // Acceptance: the receipt replaced the adjustment; still ₦30,000 paid.
        $this->assertSame(0, DB::table('payments')->where('invoice_id', $acc)->where('gateway', 'LEGACY')->count());
        $this->assertEquals(30000, DB::table('invoices')->where('id', $acc)->value('amount_paid'));
        $this->assertSame('PAID', DB::table('invoices')->where('id', $acc)->value('status'));
        // Tuition: both halves are now real receipts; total unchanged.
        $this->assertEquals(195000, DB::table('payments')->where('invoice_id', $tui)->where('status', 'COMPLETED')->where('gateway', 'credo')->sum('amount'));
        $this->assertEquals(195000, DB::table('invoices')->where('id', $tui)->value('amount_paid'));
        // Bob: a paid application invoice, not charged again.
        $bobInvoice = DB::table('invoices')->where('user_id', $bob->id)->first();
        $this->assertSame('PAID', $bobInvoice->status);
        $this->assertEquals(10000, $bobInvoice->amount_paid);
        // Review items were not touched.
        $this->assertSame(0, DB::table('payments')->whereIn('gateway_transaction_id', ["SHR$u", "NOP$u", "APPY$u"])->count());
        // Every file row is in the Credo archive.
        $this->assertSame(10, DB::table('legacy_credo_payments')->where('source_table', 'payment_logs')->whereBetween('legacy_id', [$b + 10, $b + 19])->count());
        // New receipts wait for "Check all with Credo".
        $this->assertNull(DB::table('payments')->where('gateway_transaction_id', "ACC1$u")->value('gateway_check_status'));

        // Applying again changes nothing: the applied receipts are now recorded.
        $again = $this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payment-checks/old-log')->assertOk()->json('data.plan');
        $this->assertSame(0, $again['summary']['toApply']);
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk();
        $this->assertSame(1, DB::table('payments')->where('gateway_transaction_id', "ACC1$u")->count());
    }

    private function oldRow(string $table, int $id, string $createdAt, array $extra = []): void
    {
        $data = json_encode(['id' => $id, 'created_at' => $createdAt] + $extra);
        DB::table('legacy_archive_rows')->insert(['legacy_table' => $table, 'legacy_id' => (string) $id, 'data' => $data, 'row_hash' => md5($data), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_early_receipts_logged_against_old_student_accounts_are_matched(): void
    {
        $u = $this->u;
        $b = $this->base;
        // Old id $b+1: only an old student account (users table), as for the 2024 receipts.
        $eze = $this->user("eze$u");
        DB::table('legacy_id_map')->insert([
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 1), 'entity' => 'user', 'new_table' => 'users', 'new_id' => $eze->id, 'created_at' => now()],
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 1), 'entity' => 'student', 'new_table' => 'students', 'new_id' => 1, 'created_at' => now()],
        ]);
        $this->oldRow('users', $b + 1, '2024-09-01 10:00:00', ['role' => 'STUDENT']);
        $acc = $this->invoice($eze, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-u1"]]);

        // Old id $b+2 is both an applicant (created AFTER the payment) and a student account (created before): the student paid.
        $fay = $this->user("fay$u");
        $gil = $this->user("gil$u");
        $this->migrated($b + 2, $gil);
        $this->oldRow('application_payments', $b + 2, '2026-06-01 10:00:00');
        DB::table('legacy_id_map')->insert([
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 2), 'entity' => 'user', 'new_table' => 'users', 'new_id' => $fay->id, 'created_at' => now()],
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 2), 'entity' => 'student', 'new_table' => 'students', 'new_id' => 1, 'created_at' => now()],
        ]);
        $this->oldRow('users', $b + 2, '2024-08-01 10:00:00', ['role' => 'STUDENT']);
        $fayAcc = $this->invoice($fay, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-u2"]]);

        // Old id $b+3 is two different people who both existed when it was paid: not applied.
        $hal = $this->user("hal$u");
        $ivy = $this->user("ivy$u");
        $this->migrated($b + 3, $hal);
        $this->oldRow('application_payments', $b + 3, '2024-01-01 10:00:00');
        DB::table('legacy_id_map')->insert([
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 3), 'entity' => 'user', 'new_table' => 'users', 'new_id' => $ivy->id, 'created_at' => now()],
            ['legacy_table' => 'users', 'legacy_id' => (string) ($b + 3), 'entity' => 'student', 'new_table' => 'students', 'new_id' => 1, 'created_at' => now()],
        ]);

        $file = $this->file([
            [$b + 10, $b + 1, 'Acceptance Fee Payment', 30000, "EZE$u", 'Paid', '2024-2025'],
            [$b + 11, $b + 2, 'Acceptance Fee Payment', 30000, "FAY$u", 'Paid', '2024-2025'],
            [$b + 12, $b + 3, 'Acceptance Fee Payment', 30000, "AMB$u", 'Paid', '2024-2025'],
        ]);
        $plan = $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json('data.plan');
        $by = collect($plan['receipts'])->keyBy('reference');
        $this->assertSame('REPLACES_ADJUSTMENT', $by["EZE$u"]['outcome'], $by["EZE$u"]['message']);
        $this->assertStringStartsWith('old student account', $by["EZE$u"]['person']['matchedBy']);
        $this->assertSame('REPLACES_ADJUSTMENT', $by["FAY$u"]['outcome'], $by["FAY$u"]['message']);
        $this->assertSame($fay->id, $by["FAY$u"]['person']['id']);
        $this->assertSame('AMBIGUOUS_PERSON', $by["AMB$u"]['outcome']);

        $upload = DB::table('legacy_payment_log_uploads')->max('id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk();
        $this->assertSame(0, DB::table('payments')->whereIn('invoice_id', [$acc, $fayAcc])->where('gateway', 'LEGACY')->count());
        $this->assertSame('users', DB::table('legacy_credo_payments')->where('source_table', 'payment_logs')->where('legacy_id', $b + 10)->value('legacy_person_table'));
        $this->assertSame(0, DB::table('payments')->where('gateway_transaction_id', "AMB$u")->count());
    }

    public function test_a_wrong_merge_is_flagged_undone_and_credited_to_the_person_bursary_chooses(): void
    {
        $u = $this->u;
        $b = $this->base;
        // Old student account #$b+1 (Emmanuel) was merged into Maurice's account (a shared reg number).
        $maurice = User::query()->create(['email' => "mau$u@test.local", 'username' => "mau$u", 'first_name' => 'Maurice', 'last_name' => 'Arum', 'password_hash' => bcrypt('x')]);
        $emmanuel = User::query()->create(['email' => "emm$u@test.local", 'username' => "emm$u", 'first_name' => 'Emmanuel', 'last_name' => 'Eni', 'password_hash' => bcrypt('x')]);
        DB::table('legacy_id_map')->insert(['legacy_table' => 'users', 'legacy_id' => (string) ($b + 1), 'entity' => 'user', 'new_table' => 'users', 'new_id' => $maurice->id, 'created_at' => now()]);
        $this->oldRow('users', $b + 1, '2024-09-01 10:00:00', ['role' => 'STUDENT', 'email' => "old$u@test.local", 'first_name' => 'Emmanuel', 'last_name' => 'Eni']);
        $this->feeType('APPLICATION', 10000);
        // A payment this tool applied earlier, before the identity check existed.
        $inv = $this->invoice($maurice, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-m1"]]);
        $file = $this->file([[$b + 10, $b + 1, 'Acceptance Fee Payment', 30000, "EMM$u", 'Paid', null]]);
        $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])->assertOk();
        $paymentId = DB::table('payments')->insertGetId(['invoice_id' => $inv, 'amount' => 30000, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "EMM$u", 'gateway_transaction_id' => "EMM$u", 'status' => 'COMPLETED', 'paid_at' => now(), 'verified_via' => 'LEGACY_IMPORT', 'created_at' => now(), 'updated_at' => now()]);
        $adj = DB::table('payments')->where('invoice_id', $inv)->where('gateway', 'LEGACY')->first();
        DB::table('payments')->where('id', $adj->id)->delete();
        app(\App\Modules\Audit\Services\AuditService::class)->log(['userId' => $this->sa->id, 'action' => 'APPLY_OLD_PAYMENT_LOG', 'entityType' => 'Payment', 'entityId' => $paymentId,
            'newValues' => ['reference' => "EMM$u", 'amount' => 30000, 'outcome' => 'REPLACES_ADJUSTMENT', 'invoiceId' => $inv, 'replacedAdjustments' => [['id' => $adj->id, 'reference' => $adj->reference_number, 'amount' => 30000, 'left' => 0]], 'legacyId' => $b + 10, 'invoiceAmountBefore' => 30000]]);

        $plan = $this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payment-checks/old-log')->assertOk()->json('data.plan');
        $r = collect($plan['receipts'])->firstWhere('reference', "EMM$u");
        $this->assertSame('WRONG_PERSON', $r['outcome'], $r['message']);
        $this->assertSame($paymentId, $r['undoPaymentId']);

        // Undo: the receipt goes, Maurice's old-portal credit comes back, the receipt waits for a decision.
        $plan = $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/payments/$paymentId/undo")->assertOk()->json('data.plan');
        $this->assertFalse(DB::table('payments')->where('id', $paymentId)->exists());
        $this->assertEquals(30000, DB::table('payments')->where('invoice_id', $inv)->where('gateway', 'LEGACY')->sum('amount'));
        $this->assertEquals(30000, DB::table('invoices')->where('id', $inv)->value('amount_paid'));
        $this->assertSame('ON_HOLD', collect($plan['receipts'])->firstWhere('reference', "EMM$u")['outcome']);

        // Bursary credits Emmanuel.
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/decisions', ['reference' => "EMM$u", 'action' => 'PERSON', 'person' => 'nobody@nowhere.test'])->assertStatus(422);
        $plan = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/decisions', ['reference' => "EMM$u", 'action' => 'PERSON', 'person' => "emm$u@test.local"])->assertOk()->json('data.plan');
        $r = collect($plan['receipts'])->firstWhere('reference', "EMM$u");
        $this->assertSame('NEW_INVOICE', $r['outcome'], $r['message']);
        $this->assertSame($emmanuel->id, $r['person']['id']);
        $upload = DB::table('legacy_payment_log_uploads')->max('id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk();
        $this->assertSame($emmanuel->id, (int) DB::table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')->where('payments.gateway_transaction_id', "EMM$u")->value('invoices.user_id'));
    }

    public function test_an_unapplied_receipt_on_a_wrong_merge_is_not_applied(): void
    {
        $u = $this->u;
        $b = $this->base;
        $maurice = User::query()->create(['email' => "mau$u@test.local", 'username' => "mau$u", 'first_name' => 'Maurice', 'last_name' => 'Arum', 'password_hash' => bcrypt('x')]);
        DB::table('legacy_id_map')->insert(['legacy_table' => 'users', 'legacy_id' => (string) ($b + 1), 'entity' => 'user', 'new_table' => 'users', 'new_id' => $maurice->id, 'created_at' => now()]);
        $this->oldRow('users', $b + 1, '2024-09-01 10:00:00', ['role' => 'STUDENT', 'email' => "old$u@test.local", 'first_name' => 'Emmanuel', 'last_name' => 'Eni']);
        $this->invoice($maurice, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-m2"]]);
        $file = $this->file([[$b + 10, $b + 1, 'Acceptance Fee Payment', 30000, "EMX$u", 'Paid', null]]);
        $plan = $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json('data.plan');
        $this->assertSame('IDENTITY_MISMATCH', $plan['receipts'][0]['outcome']);
        $this->assertSame(0, $plan['summary']['toApply']);
    }

    public function test_add_anyway_puts_a_confirmed_second_payment_on_the_invoice(): void
    {
        $u = $this->u;
        $b = $this->base;
        $ada = $this->user("ada$u");
        $this->migrated($b + 1, $ada);
        $tui = $this->invoice($ada, 'TUITION', '2025/2026', 97500, [['amount' => 97500, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "T1$u", 'gateway_transaction_id' => "T1$u"]]);
        $file = $this->file([[$b + 10, $b + 1, 'Tuition Fee Payment', 97500, "T2$u", 'Paid', '2025/2026']]);
        $plan = $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json('data.plan');
        $this->assertSame('ALREADY_PAID', $plan['receipts'][0]['outcome']);

        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/decisions', ['reference' => "T2$u", 'action' => 'ADD_ANYWAY'])->assertStatus(422);
        $plan = $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/decisions', ['reference' => "T2$u", 'action' => 'ADD_ANYWAY', 'note' => 'Credo shows both, second semester'])->assertOk()->json('data.plan');
        $this->assertSame('ADD_ANYWAY', $plan['receipts'][0]['outcome']);
        $upload = DB::table('legacy_payment_log_uploads')->max('id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk();
        $this->assertEquals(195000, DB::table('invoices')->where('id', $tui)->value('amount'));
        $this->assertEquals(195000, DB::table('invoices')->where('id', $tui)->value('amount_paid'));

        // Undo puts the invoice back as it was.
        $pid = (int) DB::table('payments')->where('gateway_transaction_id', "T2$u")->value('id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/payments/$pid/undo")->assertOk();
        $this->assertEquals(97500, DB::table('invoices')->where('id', $tui)->value('amount'));
        $this->assertEquals(97500, DB::table('invoices')->where('id', $tui)->value('amount_paid'));
    }

    public function test_check_all_stops_with_the_reason_when_credo_cannot_be_reached(): void
    {
        \App\Models\Configuration\Setting::query()->updateOrCreate(['group' => 'credo', 'key' => 'credo_secret_key'], ['value' => 'sk_live_x']);
        $credo = 403;
        \Illuminate\Support\Facades\Http::fake(function () use (&$credo) {
            return \Illuminate\Support\Facades\Http::response(['message' => $credo === 403 ? 'Access denied' : 'Transaction not found'], $credo);
        });
        $ada = $this->user("ada{$this->u}");
        $this->invoice($ada, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-{$this->u}-c1"]]);

        $this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payment-checks/credo-status')->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.message', fn ($m) => str_contains($m, '403'));
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/check-batch')->assertStatus(503);
        $this->assertNull(DB::table('payments')->where('reference_number', "LEGACY-ADJ-{$this->u}-c1")->value('gateway_check_status'), 'nothing marked');

        $credo = 404;
        app()->forgetInstance(\App\Modules\Fee\Services\PaymentCheckService::class);
        $this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payment-checks/credo-status')->assertOk()->assertJsonPath('data.ok', true);
    }

    public function test_a_file_that_is_not_payment_logs_is_refused_with_a_clear_message(): void
    {
        $file = UploadedFile::fake()->createWithContent('users.sql', "INSERT INTO `users` (`id`) VALUES (1);");
        $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'payment_logs'));
    }

    public function test_only_a_super_admin_can_upload(): void
    {
        $admin = $this->user("ad{$this->u}", 'admin');
        $this->actingAs($admin, 'api')->getJson('/api/v1/fees/payment-checks/old-log')->assertForbidden();
    }

    /** 2026-11-25: a mistaken apply is listed and undone in one go, safely. */
    public function test_applied_receipts_are_listed_and_undone_together(): void
    {
        $u = $this->u;
        $b = $this->base;
        $ada = $this->user("ua$u");
        $bob = $this->user("ub$u");
        $this->migrated($b + 1, $ada);
        $this->migrated($b + 2, $bob);
        $this->feeType('APPLICATION', 10000);
        $acc = $this->invoice($ada, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u-u1"]]);

        $this->actingAs($this->sa, 'api')->post('/api/v1/fees/payment-checks/old-log', ['file' => $this->file([
            [$b + 10, $b + 1, 'Acceptance Fee Payment', 30000, "UAC$u", 'Paid', null],   // replaces the old-portal credit
            [$b + 11, $b + 2, 'Application Fee', 10000, "UAP$u", 'Paid', '2024-2025'],    // makes a new invoice
        ])], ['Accept' => 'application/json'])->assertOk();
        $upload = DB::table('legacy_payment_log_uploads')->max('id');
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/old-log/$upload/apply")->assertOk();

        $applied = collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/fees/payment-checks/old-log/applied')->assertOk()->json('data'))
            ->whereIn('reference', ["UAC$u", "UAP$u"]);
        $this->assertCount(2, $applied);
        $this->assertTrue($applied->firstWhere('reference', "UAC$u")['replacedOldCredit']);
        $this->assertNotNull($applied->first()['appliedAt']);

        $ids = $applied->pluck('paymentId')->all();
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/undo', ['paymentIds' => $ids])
            ->assertOk()->assertJsonPath('data.undone', 2)->assertJsonPath('data.skipped', 0);

        $this->assertSame(0, DB::table('payments')->whereIn('id', $ids)->count(), 'the receipts are gone');
        $this->assertEquals(30000, DB::table('payments')->where('invoice_id', $acc)->where('gateway', 'LEGACY')->sum('amount'), 'the old-portal credit is back');
        $this->assertSame(0, DB::table('invoices')->where('user_id', $bob->id)->count(), 'the invoice it made is removed');
        $this->assertSame(2, DB::table('legacy_payment_log_decisions')->whereIn('reference_key', [strtolower("UAC$u"), strtolower("UAP$u")])->where('action', 'HOLD')->count(), 'held, not applied again');

        // Undoing again skips them; a student can't.
        $this->actingAs($this->sa, 'api')->postJson('/api/v1/fees/payment-checks/old-log/undo', ['paymentIds' => $ids])->assertOk()->assertJsonPath('data.undone', 0);
        $this->actingAs($ada, 'api')->postJson('/api/v1/fees/payment-checks/old-log/undo', ['paymentIds' => $ids])->assertForbidden();
    }

    /** 2026-11-25: a confirmation made by hand can be undone; a Credo one can't. */
    public function test_a_manual_confirmation_can_be_undone(): void
    {
        $u = $this->u;
        $ada = $this->user("uc$u");
        $inv = $this->invoice($ada, 'ACCEPTANCE', null, 30000, [['amount' => 30000, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => "UCF$u", 'gateway_transaction_id' => "UCF$u"]]);
        $pid = (int) DB::table('payments')->where('invoice_id', $inv)->value('id');
        DB::table('payments')->where('id', $pid)->update(['gateway_check_status' => 'NOT_FOUND', 'gateway_check_message' => 'Not found at Credo.']);

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/$pid/confirm", ['note' => 'Seen on the bank statement'])
            ->assertOk()->assertJsonPath('data.check.status', 'CONFIRMED')->assertJsonPath('data.check.manual', true);

        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/$pid/unconfirm", ['reason' => 'Confirmed by mistake'])
            ->assertOk()->assertJsonPath('data.check.status', 'NOT_FOUND')->assertJsonPath('data.check.manual', false);
        $this->assertStringContainsString('Confirmation undone', (string) DB::table('payments')->where('id', $pid)->value('gateway_check_message'));

        // A Credo confirmation is not undone here.
        DB::table('payments')->where('id', $pid)->update(['gateway_check_status' => 'CONFIRMED', 'gateway_check_message' => 'Paid at the gateway.']);
        $this->actingAs($this->sa, 'api')->postJson("/api/v1/fees/payment-checks/$pid/unconfirm", [])->assertStatus(422);
    }
}
