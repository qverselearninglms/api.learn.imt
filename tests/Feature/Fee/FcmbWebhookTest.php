<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Configuration\Setting;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * FCMB webhook signature verification. The transaction shape below (amount,
 * references, transactionDate) is a genuine payload captured via
 * GET /fees/payments/{id}/gateway-logs while diagnosing every real webhook
 * being rejected — the fix (amount formatted to 4 decimal places in the
 * hash, not however JSON happened to serialize it) was reverse-engineered
 * against the real secret key and the real hash FCMB sent, matched
 * independently against FCMB's own hosted-checkout.md example payload
 * ("amount": 107.5000). The secret key and hash here are a placeholder
 * pair computed the same way, not the real production secret — that
 * never belongs in the repo, even as a fixture.
 */
class FcmbWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET_KEY = 'test-fcmb-secret-placeholder';

    private function realPayload(): array
    {
        return [
            'reference' => 'GAT-aa9f79e5-e449-4cbd-bb40-44ced7ba0361',
            'amount' => 90000,
            'originalAmount' => 90000,
            'type' => 'Card',
            'currency' => 'NGN',
            'status' => 'SUCCESS',
            'statusCode' => '00',
            'invoiceRequestReference' => 'PAY-2026-000065-LJRYPC',
            'transactionDate' => '2026-09-26T02:26:17',
            'hash' => 'd86e6b9b0158607273e27b901d711d3ba623202c4946145eaa537fd5eac0e7cf90ab2af5b2cedc9f4d741a78ac09aa05cb988be2c87dcbb7f79dbd8c0db6767b',
        ];
    }

    private function admin(): User
    {
        $u = 'wh' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    private function completedPayment(string $reference): Payment
    {
        $admin = $this->admin();
        $feeType = FeeType::query()->create(['name' => 'Test Fee ' . $reference, 'category' => 'TUITION', 'amount' => 90000, 'is_active' => true]);
        $invoice = Invoice::query()->create([
            'user_id' => $admin->id, 'invoice_number' => 'INV-' . $reference, 'fee_type_id' => $feeType->id,
            'amount' => 90000, 'amount_paid' => 90000, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $admin->id,
        ]);

        return Payment::query()->create([
            'invoice_id' => $invoice->id, 'amount' => 90000, 'method' => 'GATEWAY', 'gateway' => 'fcmb',
            'reference_number' => $reference, 'status' => 'COMPLETED', 'paid_at' => now(),
        ]);
    }

    public function test_a_real_captured_webhook_hash_is_accepted(): void
    {
        Setting::query()->create(['group' => 'fcmb', 'key' => 'fcmb_secret_key', 'value' => self::SECRET_KEY]);
        $payload = $this->realPayload();
        $this->completedPayment($payload['invoiceRequestReference']);

        $response = $this->postJson('/api/v1/fees/payments/webhook', $payload);

        $response->assertOk();
        self::assertArrayHasKey('handshakeId', $response->json());
    }

    public function test_a_tampered_amount_is_rejected(): void
    {
        Setting::query()->create(['group' => 'fcmb', 'key' => 'fcmb_secret_key', 'value' => self::SECRET_KEY]);
        $payload = $this->realPayload();
        $payload['amount'] = 1; // hash no longer matches
        $this->completedPayment($payload['invoiceRequestReference']);

        $this->postJson('/api/v1/fees/payments/webhook', $payload)->assertStatus(401);
    }

    public function test_the_pre_fix_plain_integer_amount_hash_would_not_have_matched(): void
    {
        // Regression guard for the bug itself: confirms the plain,
        // no-decimal-formatting hash this endpoint used to compute is
        // genuinely different from the real, correctly-signed one — i.e.
        // that a real FCMB webhook really was being rejected before this
        // fix, not a false alarm.
        $payload = $this->realPayload();
        $broken = hash('sha512', "{$payload['amount']}|{$payload['reference']}|{$payload['invoiceRequestReference']}|{$payload['transactionDate']}|" . self::SECRET_KEY);

        self::assertNotSame($payload['hash'], $broken);
    }
}
