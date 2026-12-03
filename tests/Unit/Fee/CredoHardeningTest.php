<?php

namespace Tests\Unit\Fee;

use App\Http\Middleware\EnsureIdempotentRequest;
use App\Models\Payment\GatewayCredential;
use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use App\Modules\Fee\Services\CredoGatewayClient;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Credo hardening (2026-11-16), runnable with no database:
 * return-URL allow-list, checkout-link check, verify retries/timeouts,
 * the money conversion at the gateway boundary, and the idempotency hash.
 */
class CredoHardeningTest extends TestCase
{
    private function client(): CredoGatewayClient
    {
        $g = new PaymentGateway(['provider' => 'credo']);
        $creds = collect(['public_key' => 'pk', 'secret_key' => 'sk', 'base_url' => 'https://credo.example'])
            ->map(fn ($v, $k) => tap(new GatewayCredential(['field' => $k, 'is_secret' => false]), fn ($c) => $c->value = $v))->values();
        $g->setRelation('credentials', $creds);

        return new CredoGatewayClient($g);
    }

    public function test_the_payer_is_only_sent_back_to_this_portal(): void
    {
        config(['app.frontend_url' => 'https://odl.example.edu', 'payments.allowed_return_hosts' => ['admissions.example.edu']]);

        $this->assertTrue(PaymentService::isAllowedReturnUrl('https://odl.example.edu/student/fees?x=1'));
        $this->assertTrue(PaymentService::isAllowedReturnUrl('https://admissions.example.edu/pay'));
        $this->assertFalse(PaymentService::isAllowedReturnUrl('https://evil.example/odl.example.edu'));
        $this->assertFalse(PaymentService::isAllowedReturnUrl('https://odl.example.edu.evil.example/'));
        $this->assertFalse(PaymentService::isAllowedReturnUrl('//evil.example/x'));
        $this->assertFalse(PaymentService::isAllowedReturnUrl('javascript:alert(1)'));
        $this->assertFalse(PaymentService::isAllowedReturnUrl('/relative/path'));
    }

    public function test_initialize_sends_kobo_and_rejects_a_reply_without_a_secure_checkout_link(): void
    {
        $sent = null;
        $replies = [
            ['data' => ['authorizationUrl' => 'https://pay.example/x', 'credoReference' => 'CR-1']],
            ['data' => ['credoReference' => 'CR-2']],
        ];
        Http::fake(function (HttpRequest $r) use (&$sent, &$replies) {
            $sent ??= $r->data();

            return Http::response(array_shift($replies));
        });
        $out = $this->client()->initializeCheckout(1234.56, 'PAY-1', 'a@b.c', 'https://api.example/cb');
        $this->assertSame(123456, $sent['amount']);
        $this->assertSame('callbackUrl', array_keys(array_intersect_key($sent, ['callbackUrl' => 1]))[0]);
        $this->assertSame('CR-1', $out['reference']);

        $this->expectException(GatewayHttpException::class);
        $this->client()->initializeCheckout(10, 'PAY-2', 'a@b.c', null);
    }

    public function test_verify_is_retried_on_a_5xx_and_reads_kobo_back_to_naira(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls < 3
                ? Http::response('busy', 503)
                : Http::response(['data' => ['status' => 0, 'transAmount' => 5000, 'currencyCode' => 'NGN', 'businessRef' => 'PAY-1', 'statusMessage' => 'Successfully processed']]);
        });
        $r = $this->client()->verifyTransaction('CR-1');
        $this->assertSame(3, $calls);
        $this->assertSame('success', $r['status']);
        $this->assertSame(5000.0, $r['amount']);
        $this->assertSame('PAY-1', $r['businessRef']);
    }

    public function test_verify_reads_in_progress_as_pending_and_a_declined_message_as_failed(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['data' => ['status' => 3, 'statusMessage' => 'Transaction pending']])
            ->push(['data' => ['status' => 1, 'statusMessage' => 'Card declined']])]);
        $this->assertSame('pending', $this->client()->verifyTransaction('CR-1')['status']);
        $this->assertSame('failed', $this->client()->verifyTransaction('CR-1')['status']);
    }

    public function test_the_idempotency_hash_ignores_key_order(): void
    {
        $m = new \ReflectionMethod(EnsureIdempotentRequest::class, 'canonical');
        $a = $m->invoke(null, ['amount' => 5, 'meta' => ['b' => 1, 'a' => 2], 'list' => [3, 1]]);
        $b = $m->invoke(null, ['list' => [3, 1], 'meta' => ['a' => 2, 'b' => 1], 'amount' => 5]);
        $this->assertSame(json_encode($a), json_encode($b));
        $this->assertNotSame(json_encode($m->invoke(null, ['list' => [1, 3]])), json_encode($m->invoke(null, ['list' => [3, 1]])));
    }
}
