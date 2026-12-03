<?php

namespace Tests\Unit\Fee;

use App\Models\Payment\Payment;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Exceptions\GatewayHttpException;
use App\Modules\Fee\Services\PaymentCheckService;
use App\Modules\Fee\Services\PaymentGatewayResolver;
use Tests\TestCase;

/** How a payment is judged against the gateway's answer (no database). */
class PaymentCheckRulesTest extends TestCase
{
    private function judge(array $attrs, ?array $answer = null, ?\Throwable $error = null): array
    {
        $client = $this->createMock(\App\Modules\Fee\Contracts\PaymentGatewayContract::class);
        $error !== null ? $client->method('verifyTransaction')->willThrowException($error) : $client->method('verifyTransaction')->willReturn($answer ?? []);
        $resolver = $this->createMock(PaymentGatewayResolver::class);
        $resolver->method('resolveForPayment')->willReturn($client);
        $svc = new PaymentCheckService($resolver, $this->createMock(AuditService::class));
        (new \ReflectionProperty($svc, 'credoClient'))->setValue($svc, $client);   // Credo payments use the live Credo client
        $p = (new Payment())->forceFill($attrs + ['method' => 'GATEWAY', 'gateway' => 'CREDO', 'reference_number' => 'PAY-1', 'amount' => 100, 'is_test_mode' => false]);
        $m = new \ReflectionMethod($svc, 'ask');

        return $m->invoke($svc, $p);
    }

    public function test_confirmed_when_paid_with_same_amount(): void
    {
        $this->assertSame('CONFIRMED', $this->judge([], ['status' => 'success', 'amount' => 100.0])[0]);
    }

    public function test_amount_mismatch(): void
    {
        $this->assertSame('AMOUNT_MISMATCH', $this->judge([], ['status' => 'success', 'amount' => 50.0])[0]);
    }

    public function test_not_paid_at_gateway(): void
    {
        $this->assertSame('NOT_PAID', $this->judge([], ['status' => 'pending', 'amount' => null])[0]);
    }

    public function test_not_found(): void
    {
        $this->assertSame('NOT_FOUND', $this->judge([], null, new GatewayHttpException('x', 404, 'Not found'))[0]);
    }

    public function test_auth_failure_is_an_error_not_a_verdict(): void
    {
        $this->assertSame('ERROR', $this->judge([], null, new GatewayHttpException('x', 403, 'Access denied'))[0]);
    }

    public function test_card_and_bank_transfer_imports_are_checked_with_credo(): void
    {
        $paid = ['status' => 'success', 'amount' => 100.0];
        $this->assertSame('CONFIRMED', $this->judge(['method' => 'CARD', 'gateway' => null], $paid)[0]);
        $this->assertSame('CONFIRMED', $this->judge(['method' => 'BANK_TRANSFER', 'gateway' => 'credo', 'gateway_transaction_id' => 'TX-1'], $paid)[0]);
        $this->assertSame('NOT_FOUND', $this->judge(['method' => 'CARD', 'gateway' => null], null, new GatewayHttpException('x', 404, 'Not found'))[0]);
    }

    public function test_test_and_legacy_adjustments_are_not_checked(): void
    {
        $this->assertSame('NOT_CHECKABLE', $this->judge(['is_test_mode' => true])[0]);
        $this->assertSame('NOT_CHECKABLE', $this->judge(['gateway' => 'LEGACY', 'method' => 'BANK_TRANSFER'])[0]);
    }
}
