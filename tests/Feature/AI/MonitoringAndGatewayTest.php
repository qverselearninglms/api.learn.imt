<?php

namespace Tests\Feature\AI;

use Anthropic\Client;
use Anthropic\RequestOptions;
use App\Modules\AI\Services\AiCall;
use App\Modules\AI\Services\AiGateway;
use App\Modules\AI\Services\AnthropicAiGateway;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Super-admin monitoring, the real gateway's guards and logging, and the AI commands (2026-12-09). */
class MonitoringAndGatewayTest extends AiFeatureTestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    /** The real gateway, with Anthropic replaced by canned HTTP responses. */
    private function realGateway(int $responses = 1): AnthropicAiGateway
    {
        $body = json_encode(['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => 'AI connection successful.']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]);
        $mock = new MockHandler(array_fill(0, $responses, new Response(200, ['Content-Type' => 'application/json'], $body)));
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->sent));
        $client = new Client(apiKey: 'test-key', requestOptions: RequestOptions::with(maxRetries: 0, transporter: new Guzzle(['handler' => $stack])));
        $this->app->instance(Client::class, $client);
        $gateway = $this->app->make(AnthropicAiGateway::class);
        $this->app->instance(AiGateway::class, $gateway);

        return $gateway;
    }

    public function test_monitoring_is_for_super_admins_only(): void
    {
        foreach (['/controls', '/overview', '/quality', '/jobs', '/conversations'] as $path) {
            $this->actingAs($this->tutor, 'api')->getJson("/api/v1/ai/admin$path")->assertForbidden();
            $this->actingAs($this->superAdmin, 'api')->getJson("/api/v1/ai/admin$path")->assertOk();
        }
    }

    public function test_the_connection_test_works_before_any_feature_is_enabled_and_logs_cost(): void
    {
        config(['ai.enabled' => true, 'services.anthropic.key' => 'test-key']);
        $this->realGateway();
        $data = $this->actingAs($this->superAdmin, 'api')->postJson('/api/v1/ai/admin/test-connection')->assertOk()->json('data');
        $this->assertSame('OK', $data['status']);
        $this->assertSame('AI connection successful.', $data['message']);

        $row = DB::table('ai_requests')->where('id', $data['requestId'])->first();
        $this->assertSame('ADMIN_TEST', $row->feature);
        // 1000 input x $4/M + 100 output x $20/M = $0.006
        $this->assertSame(6000, (int) $row->cost_usd_micros);

        $sentBody = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertSame('claude-opus-5-5', $sentBody['model']);
        $this->assertSame(['type' => 'ephemeral'], $sentBody['system'][0]['cache_control']);
        $this->assertSame('low', $sentBody['output_config']['effort']);
        $this->assertArrayNotHasKey('thinking', $sentBody);
    }

    public function test_the_gateway_guards_in_order(): void
    {
        $gateway = $this->realGateway(1);
        $call = fn () => new AiCall('SUPPORT', $this->student, [['role' => 'user', 'content' => 'hi']], 'test');

        $this->assertSame('BLOCKED_DISABLED', $gateway->run($call())->status, 'AI_ENABLED off');
        $this->enableFeature('SUPPORT');
        DB::table('ai_global_settings')->update(['kill_switch' => true]);
        $this->assertSame('BLOCKED_DISABLED', $gateway->run($call())->status, 'kill switch');
        DB::table('ai_global_settings')->update(['kill_switch' => false]);
        $this->assertSame('BLOCKED_ROLE', $gateway->run(new AiCall('SUPPORT', $this->tutor, [['role' => 'user', 'content' => 'hi']], 'test'))->status);
        DB::table('ai_feature_settings')->where('feature', 'SUPPORT')->update(['monthly_budget_usd_micros' => 0]);
        $this->assertSame('BLOCKED_BUDGET', $gateway->run($call())->status, 'no budget set');
        DB::table('ai_feature_settings')->where('feature', 'SUPPORT')->update(['monthly_budget_usd_micros' => 10_000_000, 'daily_user_limit' => 1]);
        $this->assertSame('OK', $gateway->run($call())->status);
        $this->assertSame('BLOCKED_LIMIT', $gateway->run($call())->status, 'daily limit');
        $this->assertCount(1, $this->sent, 'blocked calls never reach Anthropic');

        $this->enableFeature('STUDY');
        $this->assertSame('BLOCKED_COURSE', $gateway->run(new AiCall('STUDY', $this->outsider, [['role' => 'user', 'content' => 'hi']], 'test', $this->offering))->status);
    }

    public function test_conversation_review_lists_without_content_and_opening_one_needs_a_reason(): void
    {
        $id = DB::table('ai_conversations')->insertGetId(['feature' => 'SUPPORT', 'user_id' => $this->student->id, 'title' => 'Fees', 'status' => 'ESCALATED', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_messages')->insert(['conversation_id' => $id, 'role' => 'user', 'content' => '[{"type":"text","text":"private question"}]', 'created_at' => now()]);

        $rows = $this->actingAs($this->superAdmin, 'api')->getJson('/api/v1/ai/admin/conversations?filter=ESCALATED&search='.$this->u)->assertOk()->json('data');
        $this->assertSame($id, $rows[0]['id']);
        $this->assertSame(1, (int) $rows[0]['messages']);
        $this->assertStringNotContainsString('private question', json_encode($rows));

        $this->actingAs($this->superAdmin, 'api')->getJson("/api/v1/ai/admin/conversations/$id")->assertStatus(422);
        $this->actingAs($this->tutor, 'api')->getJson("/api/v1/ai/admin/conversations/$id?reason=SUPPORT&note=checking")->assertForbidden();
        $this->actingAs($this->superAdmin, 'api')->getJson("/api/v1/ai/admin/conversations/$id?reason=SUPPORT&note=Student+escalated")->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'AiConversationView', 'entity_id' => $id]);
    }

    public function test_feature_controls_are_audited(): void
    {
        $this->actingAs($this->superAdmin, 'api')->putJson('/api/v1/ai/admin/controls/features/SUPPORT', ['enabled' => true, 'monthly_budget_usd_micros' => 5_000_000])->assertOk()
            ->assertJsonPath('data.features.'.$this->featureIndex('SUPPORT').'.enabled', true);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'AiFeatureSettings', 'user_id' => $this->superAdmin->id]);
    }

    private function featureIndex(string $feature): int
    {
        return (int) array_search($feature, DB::table('ai_feature_settings')->orderBy('feature')->pluck('feature')->all(), true);
    }

    public function test_prune_removes_only_expired_messages(): void
    {
        $id = DB::table('ai_conversations')->insertGetId(['feature' => 'SUPPORT', 'user_id' => $this->student->id, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_global_settings')->update(['retention_days' => 30]);
        $old = DB::table('ai_messages')->insertGetId(['conversation_id' => $id, 'role' => 'user', 'content' => '[]', 'created_at' => now()->subDays(31)]);
        $new = DB::table('ai_messages')->insertGetId(['conversation_id' => $id, 'role' => 'user', 'content' => '[]', 'created_at' => now()->subDays(29)]);
        Artisan::call('ai:prune-conversations');
        $this->assertDatabaseMissing('ai_messages', ['id' => $old]);
        $this->assertDatabaseHas('ai_messages', ['id' => $new]);
    }

    public function test_a_budget_alert_reaches_super_admins_once(): void
    {
        DB::table('ai_feature_settings')->where('feature', 'QUIZ_GEN')->update(['monthly_budget_usd_micros' => 1000, 'alert_threshold_pct' => 80]);
        DB::table('ai_requests')->insert(['feature' => 'QUIZ_GEN', 'user_id' => $this->tutor->id, 'status' => 'OK', 'cost_usd_micros' => 900, 'created_at' => now()]);
        Artisan::call('ai:check-alerts');
        Artisan::call('ai:check-alerts');
        $key = 'budget-threshold:QUIZ_GEN:'.now()->format('Y-m');
        $this->assertSame(1, DB::table('ai_alert_dispatches')->where('alert_key', $key)->count());
        $this->assertSame(1, DB::table('notifications')->where('user_id', $this->superAdmin->id)->where('subject', 'AI budget alert')->count());
    }
}
