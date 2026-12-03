<?php

namespace Tests\Unit;

use App\Models\Payment\PaymentGateway;
use App\Modules\Fee\Services\SplitRuleService;
use Tests\TestCase;

/**
 * Payment routing (proposal, 2026-09-29) §7 — SplitRuleService::
 * toCredoSplitConfiguration() maps this app's own split_snapshot shape
 * into Credo's real wire format, confirmed 2026-10-01 against
 * docs.credocentral.com/docs/settlement/dynamic. A pure mapping function
 * (no DB), so this is a plain unit test rather than a feature test — it
 * exercises the exact example payload from that doc page to catch a
 * regression in the one part of this whole feature that reaches a real
 * payment-processor API with real money at stake.
 */
class SplitRuleCredoMappingTest extends TestCase
{
    public function test_maps_an_applied_snapshot_to_credos_exact_documented_shape(): void
    {
        $service = app(SplitRuleService::class);
        $gateway = new PaymentGateway(['provider' => 'credo']);

        $snapshot = [
            'applied' => true, 'reason' => null, 'splitRuleId' => 4, 'feeBearer' => 'INSTITUTION', 'amount' => 1000.00,
            'entries' => [
                ['settlementAccountId' => 2, 'subaccountCode' => '0441111111111', 'splitType' => 'PERCENTAGE', 'value' => 10.0, 'isDefault' => false, 'share' => 100.00],
                ['settlementAccountId' => 1, 'subaccountCode' => '0332222222222', 'splitType' => 'PERCENTAGE', 'value' => 0.0, 'isDefault' => true, 'share' => 900.00],
            ],
        ];

        $result = $service->toCredoSplitConfiguration($snapshot, $gateway);

        $this->assertSame([
            ['accountId' => '0441111111111', 'splitType' => 0, 'splitValue' => 10.0, 'isDefault' => 0],
            ['accountId' => '0332222222222', 'splitType' => 0, 'splitValue' => 0, 'isDefault' => 1],
        ], $result);
    }

    public function test_maps_a_flat_entrys_value_to_kobo(): void
    {
        $service = app(SplitRuleService::class);
        $gateway = new PaymentGateway(['provider' => 'credo']);

        $snapshot = [
            'applied' => true, 'reason' => null, 'splitRuleId' => 4, 'feeBearer' => 'INSTITUTION', 'amount' => 1000.00,
            'entries' => [
                ['settlementAccountId' => 2, 'subaccountCode' => '0441111111111', 'splitType' => 'FLAT', 'value' => 250.00, 'isDefault' => false, 'share' => 250.00],
                ['settlementAccountId' => 1, 'subaccountCode' => '0332222222222', 'splitType' => 'PERCENTAGE', 'value' => 0.0, 'isDefault' => true, 'share' => 750.00],
            ],
        ];

        $result = $service->toCredoSplitConfiguration($snapshot, $gateway);

        $this->assertSame(25000.0, $result[0]['splitValue']); // 250 naira -> 25000 kobo
        $this->assertSame(1, $result[0]['splitType']); // FLAT -> 1
    }

    public function test_returns_null_when_not_applied(): void
    {
        $service = app(SplitRuleService::class);
        $gateway = new PaymentGateway(['provider' => 'credo']);

        $snapshot = ['applied' => false, 'reason' => 'NO_RULE', 'splitRuleId' => null, 'feeBearer' => null, 'amount' => 1000.00, 'entries' => []];

        $this->assertNull($service->toCredoSplitConfiguration($snapshot, $gateway));
    }

    public function test_returns_null_for_a_non_credo_gateway(): void
    {
        $service = app(SplitRuleService::class);
        $gateway = new PaymentGateway(['provider' => 'fcmb']);

        $snapshot = [
            'applied' => true, 'reason' => null, 'splitRuleId' => 4, 'feeBearer' => 'INSTITUTION', 'amount' => 1000.00,
            'entries' => [['settlementAccountId' => 1, 'subaccountCode' => 'x', 'splitType' => 'PERCENTAGE', 'value' => 0.0, 'isDefault' => true, 'share' => 1000.00]],
        ];

        $this->assertNull($service->toCredoSplitConfiguration($snapshot, $gateway));
    }
}
