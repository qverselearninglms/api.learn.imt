<?php

namespace Tests\Feature\AI;

use App\Modules\AI\Jobs\GenerateQuizDraftJob;
use App\Modules\AI\Jobs\TranscribeLectureJob;
use App\Modules\AI\Services\AiCall;
use App\Modules\AI\Services\AiGateway;
use App\Modules\AI\Services\AiResult;
use App\Modules\AI\Services\OpenAiCompatibleGateway;
use App\Modules\AI\Services\QuizQuestionValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The free provider (Groq, OpenAI-compatible) behind the same guards
 * (2026-12-09). HTTP is faked in Groq's response format; nothing leaves.
 */
class FreeProviderGatewayTest extends AiFeatureTestCase
{
    private const URL = 'https://api.groq.com/openai/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.provider' => 'groq', 'ai.enabled' => true, 'ai.openai.key' => 'gsk_test', 'ai.openai.base_url' => 'https://api.groq.com/openai/v1',
            'ai.openai.model' => 'openai/gpt-oss-120b', 'ai.openai.max_output_tokens' => 2500, 'ai.openai.json_mode' => 'json_object',
            'ai.context_chars' => 10000, 'ai.history_messages' => 6, 'ai.quiz_batch' => 5]);
        $this->app->forgetInstance(AiGateway::class);
        $this->app->instance(AiGateway::class, $this->app->make(OpenAiCompatibleGateway::class));
    }

    private function sse(string ...$pieces): string
    {
        $body = 'data: '.json_encode(['id' => 'chatcmpl-1', 'choices' => [['delta' => ['role' => 'assistant', 'reasoning' => 'Thinking about it.']]]])."\n\n";
        foreach ($pieces as $piece) $body .= 'data: '.json_encode(['id' => 'chatcmpl-1', 'choices' => [['delta' => ['content' => $piece]]]])."\n\n";
        $body .= 'data: '.json_encode(['id' => 'chatcmpl-1', 'choices' => [['delta' => [], 'finish_reason' => 'stop']], 'x_groq' => ['usage' => ['prompt_tokens' => 900, 'completion_tokens' => 40]]])."\n\n";

        return $body."data: [DONE]\n\n";
    }

    private function completion(string $content): array
    {
        return ['id' => 'chatcmpl-2', 'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 300]];
    }

    public function test_the_provider_is_chosen_by_config(): void
    {
        $this->app->forgetInstance(AiGateway::class);
        $this->assertInstanceOf(OpenAiCompatibleGateway::class, $this->app->make(AiGateway::class));
        config(['ai.provider' => 'anthropic']);
        $this->assertInstanceOf(\App\Modules\AI\Services\AnthropicAiGateway::class, $this->app->make(AiGateway::class));
    }

    public function test_a_support_answer_streams_from_groq_and_is_logged_at_no_cost(): void
    {
        Http::fake([self::URL => Http::response($this->sse('Go to ', 'Payments.'), 200, ['Content-Type' => 'text/event-stream'])]);
        $this->enableFeature('SUPPORT');
        $this->acceptPrivacy($this->student);

        $events = $this->events($this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'How do I pay?'])->streamedContent());
        $this->assertSame('Go to Payments.', implode('', array_column($events['delta'], 'text')), 'reasoning text is never shown');
        $this->assertSame('OK', $events['done'][0]['status']);

        $row = DB::table('ai_requests')->where('id', $events['done'][0]['requestId'])->first();
        $this->assertSame('openai/gpt-oss-120b', $row->model, 'the Claude model name on the feature row is replaced');
        $this->assertSame(900, (int) $row->input_tokens);
        $this->assertSame(0, (int) $row->cost_usd_micros);

        Http::assertSent(function (Request $request) {
            $body = $request->data();
            return $request->hasHeader('Authorization', 'Bearer gsk_test') && $body['stream'] === true
                && $body['messages'][0]['role'] === 'system' && str_contains($body['messages'][0]['content'], 'help_article')
                && $body['messages'][1] === ['role' => 'user', 'content' => 'How do I pay?']
                && $body['max_tokens'] <= 2500 && in_array($body['reasoning_effort'], ['low', 'medium', 'high'], true)
                && !str_contains(json_encode($body), 'cache');
        });
    }

    public function test_a_busy_free_tier_tells_the_student_to_wait_without_retrying(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['message' => 'Rate limit reached']], 429, ['retry-after' => '7'])]);
        $this->enableFeature('SUPPORT');
        $result = app(AiGateway::class)->run(new AiCall('SUPPORT', $this->student, [['role' => 'user', 'content' => 'hi']], 'test'));
        $this->assertSame('ERROR', $result->status);
        $this->assertStringContainsString('busy', $result->message);
        $this->assertSame('RateLimitError', DB::table('ai_requests')->where('id', $result->requestId)->value('error_type'));
        Http::assertSentCount(1);
    }

    public function test_a_bad_key_is_recorded_so_the_alert_check_pauses_ai(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);
        $this->enableFeature('SUPPORT');
        $result = app(AiGateway::class)->run(new AiCall('SUPPORT', $this->student, [['role' => 'user', 'content' => 'hi']], 'test'));
        $this->assertSame('AuthenticationError', DB::table('ai_requests')->where('id', $result->requestId)->value('error_type'));
        Artisan::call('ai:check-alerts');
        $this->assertSame(1, (int) DB::table('ai_global_settings')->value('kill_switch'));
    }

    public function test_quiz_generation_waits_out_the_rate_limit_and_reads_json(): void
    {
        Sleep::fake();
        $doc = $this->readyDocument(str_repeat('Photosynthesis happens in the chloroplast. ', 1000));
        $q = fn (string $stem, string $answer) => ['type' => 'MCQ', 'stem' => $stem, 'options' => ['Chloroplast', 'Nucleus', 'Ribosome', 'Golgi body'], 'answer' => $answer, 'explanation' => 'Week 1.', 'difficulty' => 'EASY', 'bloom_level' => 'REMEMBER', 'source' => ['document_id' => $doc, 'pages' => '1']];
        $json = json_encode(['questions' => [$q('Q1 where?', 'Chloroplast'), $q('Q2 where?', 'Nucleus'), $q('Q3 where?', 'Ribosome'), $q('Q4 where?', 'Golgi body'), $q('Q5 where?', 'Chloroplast')]]);
        Http::fake([self::URL => Http::sequence()
            ->push(['error' => ['message' => 'Rate limit reached']], 429, ['retry-after' => '12'])
            ->push($this->completion("```json\n$json\n```"))]);
        $this->enableFeature('QUIZ_GEN');
        $set = DB::table('ai_question_sets')->insertGetId(['course_offering_id' => $this->offering, 'created_by' => $this->tutor->id, 'source_document_ids' => json_encode([$doc]),
            'settings' => json_encode(['number' => 5, 'types' => ['MCQ' => 5, 'TRUE_FALSE' => 0, 'SHORT_ANSWER' => 0], 'difficulty' => ['EASY' => 100, 'MEDIUM' => 0, 'HARD' => 0], 'bloomLevels' => ['REMEMBER'], 'purpose' => 'PRACTICE']),
            'status' => 'GENERATING', 'created_at' => now(), 'updated_at' => now()]);
        $job = DB::table('ai_jobs')->insertGetId(['type' => 'QUIZ_GENERATION', 'subject_type' => 'AiQuestionSet', 'subject_id' => $set, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);

        (new GenerateQuizDraftJob($set, $job))->handle(app(AiGateway::class), new QuizQuestionValidator());

        $this->assertSame('DONE', DB::table('ai_jobs')->where('id', $job)->value('status'));
        $this->assertSame(5, DB::table('ai_questions')->where('question_set_id', $set)->count());
        Sleep::assertSleptTimes(1);
        Http::assertSentCount(2);
        $sent = Http::recorded()[1][0]->data();
        $this->assertSame(['type' => 'json_object'], $sent['response_format']);
        $this->assertFalse($sent['stream']);
        $this->assertStringContainsString('JSON Schema', $sent['messages'][0]['content']);
        $this->assertLessThan(10000 + 3000, mb_strlen($sent['messages'][1]['content']), 'material is cut to the free-tier limit');
    }

    public function test_a_long_material_sends_only_what_fits(): void
    {
        Http::fake([self::URL => Http::response($this->sse('Answer.'), 200)]);
        $this->enableFeature('STUDY');
        $this->acceptPrivacy($this->student);
        $doc = $this->readyDocument(str_repeat('Long material sentence. ', 2000));
        $this->actingAs($this->student, 'api')->post('/api/v1/ai/study/chat', ['courseOfferingId' => $this->offering, 'materialId' => $doc, 'mode' => 'FREE', 'message' => 'Summarise'])->streamedContent();
        $system = Http::recorded()[0][0]->data()['messages'][0]['content'];
        $this->assertLessThan(10000 + 2000, mb_strlen($system));
    }

    public function test_a_long_transcript_is_summarised_in_parts(): void
    {
        config(['ai.context_chars' => 300]);
        $this->fake->queue(new AiResult('[00:00:01] point one', 'OK'));
        $this->fake->queue(new AiResult('[00:01:00] point two', 'OK'));
        $this->fake->queue(new AiResult('[00:02:00] point three', 'OK'));
        $record = (object) ['course_offering_id' => $this->offering];
        $method = new \ReflectionMethod(TranscribeLectureJob::class, 'condensed');
        $method->setAccessible(true);
        $out = $method->invoke(new TranscribeLectureJob(1, 1), $this->fake, $this->tutor, $record, str_repeat('word ', 150));
        $this->assertCount(3, $this->fake->calls);
        $this->assertStringContainsString('Part 1', $out);
        $this->assertLessThanOrEqual(300, mb_strlen($out));
    }

    public function test_the_command_line_connection_test(): void
    {
        Http::fake([self::URL => Http::response($this->completion('AI connection successful.'))]);
        $this->assertSame(0, Artisan::call('ai:test-connection'));
        $this->assertStringContainsString('Status: OK', Artisan::output());
        $this->assertStringNotContainsString('gsk_test', Artisan::output(), 'the key is never printed');
    }

    public function test_a_service_without_json_mode_is_asked_again_without_it(): void
    {
        config(['ai.provider' => 'nvidia', 'ai.openai.base_url' => 'https://integrate.api.nvidia.com/v1', 'ai.openai.model' => 'meta/llama-3.3-70b-instruct']);
        $url = 'https://integrate.api.nvidia.com/v1/chat/completions';
        Http::fake([$url => Http::sequence()
            ->push(['error' => ['message' => 'response_format is not supported']], 400)
            ->push($this->completion('{"ok": true}'))]);
        $result = app(AiGateway::class)->run(new AiCall('ADMIN_TEST', $this->superAdmin, [['role' => 'user', 'content' => 'hi']], 'test', null, null, ['type' => 'json_schema', 'schema' => ['type' => 'object']]));
        $this->assertSame('OK', $result->status);
        $this->assertSame('{"ok": true}', $result->text);
        $this->assertArrayHasKey('response_format', Http::recorded()[0][0]->data());
        $this->assertArrayNotHasKey('response_format', Http::recorded()[1][0]->data());
        $this->assertArrayNotHasKey('reasoning_effort', Http::recorded()[1][0]->data(), 'only gpt-oss models get reasoning_effort');
        $this->assertSame('meta/llama-3.3-70b-instruct', DB::table('ai_requests')->where('id', $result->requestId)->value('model'));
    }

    public function test_gemma_on_google_ai_studio_gets_its_instructions_in_the_user_message(): void
    {
        config(['ai.provider' => 'google', 'ai.openai.base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'ai.openai.model' => 'gemma-3-27b-it']);
        $url = 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
        Http::fake([$url => Http::sequence()
            ->push([['error' => ['code' => 400, 'message' => 'Developer instruction is not enabled for models/gemma-3-27b-it']]], 400)
            ->push($this->sse('Go to ', 'Payments.'))]);
        $this->enableFeature('SUPPORT');
        $this->acceptPrivacy($this->student);

        $events = $this->events($this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'How do I pay?'])->streamedContent());
        $this->assertSame('Go to Payments.', implode('', array_column($events['delta'], 'text')));
        $retry = Http::recorded()[1][0]->data();
        $this->assertSame(['user'], array_column($retry['messages'], 'role'));
        $this->assertStringStartsWith('Instructions (follow these', $retry['messages'][0]['content']);
        $this->assertStringEndsWith('How do I pay?', $retry['messages'][0]['content']);
        $this->assertTrue($retry['stream']);
    }

    public function test_an_ordinary_bad_request_is_not_retried_forever(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['message' => 'bad']], 400)]);
        $this->enableFeature('SUPPORT');
        $result = app(AiGateway::class)->run(new AiCall('SUPPORT', $this->student, [['role' => 'user', 'content' => 'hi']], 'test'));
        $this->assertSame('ERROR', $result->status);
        Http::assertSentCount(2);
    }

    public function test_a_wrong_google_key_counts_as_a_key_problem(): void
    {
        config(['ai.openai.base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai']);
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response([['error' => ['code' => 400, 'message' => 'API key not valid. Please pass a valid API key.', 'status' => 'INVALID_ARGUMENT']]], 400)]);
        $this->enableFeature('SUPPORT');
        $result = app(AiGateway::class)->run(new AiCall('SUPPORT', $this->student, [['role' => 'user', 'content' => 'hi']], 'test'));
        $this->assertSame('AuthenticationError', DB::table('ai_requests')->where('id', $result->requestId)->value('error_type'));
    }
}
