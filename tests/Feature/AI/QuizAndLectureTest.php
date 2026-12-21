<?php

namespace Tests\Feature\AI;

use App\Modules\AI\Jobs\GenerateQuizDraftJob;
use App\Modules\AI\Jobs\TranscribeLectureJob;
use App\Modules\AI\Services\AiResult;
use App\Modules\AI\Services\QuizQuestionValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Tutor quiz drafts to export and practice; lecture notes publishing (2026-12-09). */
class QuizAndLectureTest extends AiFeatureTestCase
{
    private function generated(int $doc): string
    {
        $q = fn (string $type, string $stem, array $options, string $answer) => ['type' => $type, 'stem' => $stem, 'options' => $options, 'answer' => $answer, 'explanation' => 'From week 1.', 'difficulty' => 'EASY', 'bloom_level' => 'REMEMBER', 'source' => ['document_id' => $doc, 'pages' => '1']];

        return json_encode(['questions' => [
            $q('MCQ', 'Where does photosynthesis happen?', ['Chloroplast', 'Nucleus', 'Ribosome', 'Golgi body'], 'Chloroplast'),
            $q('MCQ', 'What does photosynthesis make?', ['Glucose', 'Protein', 'DNA', 'Fat'], 'Glucose'),
            $q('TRUE_FALSE', 'Light is needed for photosynthesis.', ['True', 'False'], 'True'),
            $q('TRUE_FALSE', 'Roots do photosynthesis.', ['True', 'False'], 'False'),
            $q('SHORT_ANSWER', 'Name the green pigment {in leaves}.', [], 'Chlorophyll'),
        ]]);
    }

    public function test_a_tutor_generates_reviews_exports_and_publishes_a_practice_set(): void
    {
        Queue::fake();
        $doc = $this->readyDocument();
        $request = ['courseOfferingId' => $this->offering, 'sourceDocumentIds' => [$doc], 'number' => 5,
            'types' => ['MCQ' => 2, 'TRUE_FALSE' => 2, 'SHORT_ANSWER' => 1], 'difficulty' => ['EASY' => 60, 'MEDIUM' => 30, 'HARD' => 10],
            'bloomLevels' => ['REMEMBER'], 'purpose' => 'PRACTICE'];

        $this->actingAs($this->student, 'api')->postJson('/api/v1/ai/quiz/sets', $request)->assertForbidden();
        $created = $this->actingAs($this->tutor, 'api')->postJson('/api/v1/ai/quiz/sets', $request)->assertStatus(202)->json('data');
        Queue::assertPushed(GenerateQuizDraftJob::class, fn ($job) => $job->questionSetId === $created['questionSetId'] && $job->connection === 'database' && $job->queue === 'ai');

        // Run the job with a scripted model answer.
        $this->fake->queue(new AiResult($this->generated($doc), 'OK'));
        (new GenerateQuizDraftJob($created['questionSetId'], $created['jobId']))->handle($this->fake, new QuizQuestionValidator());
        $this->assertSame('DONE', DB::table('ai_jobs')->where('id', $created['jobId'])->value('status'));
        $this->assertSame('json_schema', $this->fake->calls[0]->outputFormat['type']);

        $set = $created['questionSetId'];
        $questions = $this->actingAs($this->tutor, 'api')->getJson("/api/v1/ai/quiz/sets/$set")->assertOk()->json('data.questions');
        $this->assertCount(5, $questions);

        // Nothing approved yet: no export, no publish.
        $this->actingAs($this->tutor, 'api')->post("/api/v1/ai/quiz/sets/$set/export", ['format' => 'GIFT'])->assertStatus(422);
        foreach ($questions as $q) {
            $this->actingAs($this->tutor, 'api')->postJson("/api/v1/ai/quiz/sets/$set/questions/{$q['id']}/decision", ['status' => 'APPROVED'])->assertOk();
        }
        $this->assertSame('APPROVED', DB::table('ai_question_sets')->where('id', $set)->value('status'));

        $xml = $this->actingAs($this->tutor, 'api')->post("/api/v1/ai/quiz/sets/$set/export", ['format' => 'MOODLE_XML'])->assertOk()->getContent();
        $parsed = simplexml_load_string($xml);
        $this->assertNotFalse($parsed);
        $this->assertCount(5, $parsed->question);
        $this->assertSame('multichoice', (string) $parsed->question[0]['type']);

        $gift = $this->actingAs($this->tutor, 'api')->post("/api/v1/ai/quiz/sets/$set/export", ['format' => 'GIFT'])->assertOk()->getContent();
        $this->assertStringContainsString('{=Chloroplast ~Nucleus', $gift);
        $this->assertStringContainsString('\\{in leaves\\}', $gift, 'GIFT special characters are escaped');

        // Students see the practice set only once it is published.
        $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/quiz/practice-sets?courseOfferingId={$this->offering}")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->tutor, 'api')->postJson("/api/v1/ai/quiz/sets/$set/publish-practice")->assertOk();
        $practice = $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/quiz/practice-sets?courseOfferingId={$this->offering}")->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('answer', $practice['questions'][0], 'answers are not sent before an attempt');
        $this->actingAs($this->outsider, 'api')->getJson("/api/v1/ai/quiz/practice-sets?courseOfferingId={$this->offering}")->assertForbidden();

        $ids = array_column($questions, 'id');
        $result = $this->actingAs($this->student, 'api')->postJson("/api/v1/ai/quiz/practice/$set/attempt", ['answers' => [$ids[0] => 'Chloroplast', $ids[1] => 'DNA', $ids[2] => 'true']])->assertOk()->json('data');
        $this->assertSame(2, $result['score']);
        $this->assertSame(5, $result['total']);
        $this->actingAs($this->student, 'api')->postJson("/api/v1/ai/quiz/practice/$set/attempt", ['answers' => [999999999 => 'x']])->assertStatus(422);
    }

    public function test_type_counts_must_add_up(): void
    {
        $doc = $this->readyDocument();
        $this->actingAs($this->tutor, 'api')->postJson('/api/v1/ai/quiz/sets', ['courseOfferingId' => $this->offering, 'sourceDocumentIds' => [$doc], 'number' => 10,
            'types' => ['MCQ' => 2, 'TRUE_FALSE' => 2, 'SHORT_ANSWER' => 1], 'difficulty' => ['EASY' => 100, 'MEDIUM' => 0, 'HARD' => 0],
            'bloomLevels' => ['REMEMBER'], 'purpose' => 'GRADED'])->assertStatus(422);
    }

    public function test_students_see_lecture_notes_only_after_the_tutor_publishes(): void
    {
        $recording = DB::table('ai_recordings')->insertGetId(['course_offering_id' => $this->offering, 'source' => 'MOODLE', 'source_ref' => '55', 'created_by' => $this->tutor->id, 'title' => 'Week 1 lecture', 'status' => 'REVIEW', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_lecture_notes')->insert(['recording_id' => $recording, 'summary' => 'Draft summary', 'key_points' => '[]', 'definitions' => '[]', 'revision_notes' => '', 'faq' => '[]', 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/lectures/courses/{$this->offering}")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/lectures/$recording")->assertNotFound();

        $this->actingAs($this->tutor, 'api')->putJson("/api/v1/ai/lectures/$recording/review", ['summary' => 'Reviewed summary', 'key_points' => [['point' => 'Light matters', 'timestamp_s' => 30]], 'definitions' => [], 'revision_notes' => 'Revise chapter 1', 'faq' => []])->assertOk();
        $this->actingAs($this->tutor, 'api')->postJson("/api/v1/ai/lectures/$recording/publish")->assertOk();

        $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/lectures/courses/{$this->offering}")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->student, 'api')->getJson("/api/v1/ai/lectures/$recording")->assertOk()->assertJsonPath('data.notes.summary', 'Reviewed summary');
        $this->actingAs($this->outsider, 'api')->getJson("/api/v1/ai/lectures/$recording")->assertForbidden();
    }

    public function test_adding_a_recording_needs_speech_to_text_and_queues_on_the_ai_queue(): void
    {
        Queue::fake();
        $payload = ['courseOfferingId' => $this->offering, 'moduleId' => 55, 'title' => 'Week 2'];
        config(['ai.stt.enabled' => false]);
        $this->actingAs($this->tutor, 'api')->postJson('/api/v1/ai/lectures', $payload)->assertStatus(503);
        config(['ai.stt.enabled' => true, 'ai.stt.driver' => 'whisper_local']);
        $this->actingAs($this->tutor, 'api')->postJson('/api/v1/ai/lectures', $payload)->assertStatus(202);
        Queue::assertPushed(TranscribeLectureJob::class, fn ($job) => $job->connection === 'database' && $job->queue === 'ai');
    }
}
