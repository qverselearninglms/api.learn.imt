<?php

namespace Tests\Unit\AI;

use Anthropic\Client;
use App\Models\User;
use App\Modules\AI\Services\AiCall;
use App\Modules\AI\Services\AiCourseAccess;
use App\Modules\AI\Services\AiResult;
use App\Modules\AI\Services\AnthropicAiGateway;
use App\Modules\AI\Services\FakeAiGateway;
use Tests\TestCase;

class AiGatewayTest extends TestCase
{
    public function test_fake_gateway_returns_scripted_result_without_calling_anthropic(): void
    {
        $gateway = new FakeAiGateway();
        $gateway->queue(new AiResult('scripted reply', 'OK', 42));
        $call = new AiCall('SUPPORT', new User(), [['role' => 'user', 'content' => 'Question']]);

        $this->assertSame('scripted reply', $gateway->run($call)->text);
        $this->assertCount(1, $gateway->calls);
    }

    public function test_cost_uses_input_output_cache_read_and_cache_write_prices(): void
    {
        $gateway = new AnthropicAiGateway(new Client(apiKey: 'unit-test-key'), new AiCourseAccess());
        $cost = new \ReflectionMethod($gateway, 'cost');
        $cost->setAccessible(true);

        $this->assertSame(950, $cost->invoke($gateway, [
            'input_tokens' => 100,
            'output_tokens' => 20,
            'cache_read_tokens' => 500,
            'cache_write_tokens' => 10,
        ], 'claude-opus-5-5'));
    }
}
