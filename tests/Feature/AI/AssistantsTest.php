<?php

namespace Tests\Feature\AI;

use App\Modules\AI\Services\AiResult;
use Illuminate\Support\Facades\DB;

/** Student support and study assistants end to end with the fake gateway (2026-12-09). */
class AssistantsTest extends AiFeatureTestCase
{
    public function test_support_chat_needs_the_privacy_notice_then_streams_and_saves_both_messages(): void
    {
        $this->actingAs($this->student, 'api')->postJson('/api/v1/ai/support/chat', ['message' => 'Hello'])->assertStatus(428);
        $this->actingAs($this->student, 'api')->getJson('/api/v1/ai/support/privacy-notice')->assertOk()->assertJsonPath('data.accepted', false);
        $this->actingAs($this->student, 'api')->postJson('/api/v1/ai/support/privacy-notice', ['accepted' => true])->assertOk();

        $this->fake->queue(new AiResult('Go to Payments, then choose Pay fees.', 'OK'));
        // Every lookup keyword, so each read-only records query runs against the real schema.
        $response = $this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'My fee, course, timetable, quiz and programme? Phone 08031234567']);
        $response->assertOk();
        $events = $this->events($response->streamedContent());
        $this->assertSame('Go to Payments, then choose Pay fees.', $events['delta'][0]['text']);
        $conversationId = $events['done'][0]['conversationId'];

        $saved = DB::table('ai_messages')->where('conversation_id', $conversationId)->orderBy('id')->get();
        $this->assertSame(['user', 'assistant'], $saved->pluck('role')->all());
        $this->assertStringContainsString('[PHONE REDACTED]', $saved[0]->content, 'phone numbers are never stored');
        $this->assertStringNotContainsString('08031234567', $saved[0]->content);

        // The help articles are sent first and marked for caching.
        $call = $this->fake->calls[0];
        $this->assertSame('SUPPORT', $call->feature);
        $this->assertSame(['type' => 'ephemeral'], $call->system[0]['cacheControl']);
        $this->assertSame('user', $call->messages[0]['role']);

        // Feedback, ask a human, delete.
        $assistantId = $saved[1]->id;
        $this->actingAs($this->student, 'api')->postJson("/api/v1/ai/support/messages/$assistantId/feedback", ['feedback' => 'DOWN', 'note' => 'Wrong page'])->assertOk();
        $this->actingAs($this->outsider, 'api')->postJson("/api/v1/ai/support/messages/$assistantId/feedback", ['feedback' => 'UP'])->assertNotFound();
        $ticket = $this->actingAs($this->student, 'api')->postJson("/api/v1/ai/support/conversations/$conversationId/ask-human", ['note' => 'Please call me'])->assertOk()->json('data.ticketId');
        $this->assertDatabaseHas('user_problem_events', ['id' => $ticket, 'user_id' => $this->student->id, 'state' => 'OPEN']);
        $this->assertSame('ESCALATED', DB::table('ai_conversations')->where('id', $conversationId)->value('status'));
        $this->actingAs($this->outsider, 'api')->deleteJson("/api/v1/ai/support/conversations/$conversationId")->assertNotFound();
        $this->actingAs($this->student, 'api')->deleteJson("/api/v1/ai/support/conversations/$conversationId")->assertOk();
        $this->assertDatabaseMissing('ai_messages', ['conversation_id' => $conversationId]);
    }

    public function test_a_follow_up_question_sends_the_earlier_turns(): void
    {
        $this->acceptPrivacy($this->student);
        $first = $this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'How do I log in?']);
        $id = $this->events($first->streamedContent())['done'][0]['conversationId'];
        $this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['conversationId' => $id, 'message' => 'And after that?'])->streamedContent();

        $roles = array_column($this->fake->calls[1]->messages, 'role');
        $this->assertSame(['user', 'assistant', 'user'], $roles);
    }

    public function test_only_students_use_the_support_assistant(): void
    {
        $this->actingAs($this->tutor, 'api')->getJson('/api/v1/ai/support/privacy-notice')->assertForbidden();
    }

    public function test_study_chat_is_limited_to_the_students_own_course_and_cites_material(): void
    {
        $this->acceptPrivacy($this->student);
        $this->acceptPrivacy($this->outsider);
        $payload = ['courseOfferingId' => $this->offering, 'mode' => 'EXPLAIN', 'message' => 'Explain photosynthesis'];

        $this->actingAs($this->outsider, 'api')->post('/api/v1/ai/study/chat', $payload)->assertForbidden();

        // No ready material: a plain fallback, no AI call.
        $none = $this->events($this->actingAs($this->student, 'api')->post('/api/v1/ai/study/chat', $payload)->streamedContent());
        $this->assertSame([], $this->fake->calls);
        $this->assertSame('OK', $none['done'][0]['status']);

        $doc = $this->readyDocument();
        $this->fake->queue(new AiResult('Light becomes chemical energy (Week 1 notes, p.1).', 'OK'));
        $events = $this->events($this->actingAs($this->student, 'api')->post('/api/v1/ai/study/chat', $payload + ['materialId' => $doc])->streamedContent());
        $this->assertSame($doc, $events['done'][0]['citations'][0]['document_id']);
        $call = $this->fake->calls[0];
        $this->assertSame($this->offering, $call->courseOfferingId);
        $this->assertStringContainsString('Photosynthesis turns light', $call->system[0]['text']);
        $this->assertSame(['type' => 'ephemeral'], $call->system[0]['cacheControl']);

        // Save the answer to notes; it shows on the notes list.
        $conversation = $events['done'][0]['conversationId'];
        $this->actingAs($this->student, 'api')->postJson("/api/v1/ai/study/conversations/$conversation/notes", ['messageId' => $events['done'][0]['messageId'], 'title' => 'Photosynthesis'])->assertCreated();
        $this->actingAs($this->student, 'api')->getJson('/api/v1/ai/study/notes')->assertOk()->assertJsonPath('data.0.title', 'Photosynthesis');
    }
}
