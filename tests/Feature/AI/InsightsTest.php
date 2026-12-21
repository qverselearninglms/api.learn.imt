<?php

namespace Tests\Feature\AI;

use App\Models\Payment\FeeType;
use App\Models\User\Student;
use App\Modules\Insights\Services\ExplainableModel;
use App\Modules\Insights\Services\InsightEngine;
use Illuminate\Support\Facades\DB;

/** Insights & personalisation (2026-12-14): events, nightly run, explanations, learning, privacy controls, access rules. */
final class InsightsTest extends AiFeatureTestCase
{
    private int $sessionId;
    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = (int) DB::table('course_offerings')->where('id', $this->offering)->value('academic_session_id');
        DB::table('academic_sessions')->where('id', $this->sessionId)->update(['is_active' => true]);
        $this->studentId = (int) Student::query()->where('user_id', $this->student->id)->value('id');
        DB::table('insight_settings')->update(['tracking_enabled' => true, 'predictions_enabled' => true, 'ai_personalization_enabled' => true, 'auto_learning_enabled' => false]);
    }

    /** A struggling student: lowest CA in class, poor practice, unpaid overdue fees. */
    private function struggling(): void
    {
        $offering = DB::table('course_offerings')->find($this->offering);
        DB::table('grades')->insert(['student_id' => $this->studentId, 'course_id' => $offering->course_id, 'semester_id' => $offering->semester_id, 'ca_score' => 5, 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]);
        $other = Student::query()->where('user_id', $this->outsider->id)->value('id');
        DB::table('grades')->insert(['student_id' => $other, 'course_id' => $offering->course_id, 'semester_id' => $offering->semester_id, 'ca_score' => 35, 'status' => 'DRAFT', 'created_at' => now(), 'updated_at' => now()]);
        $set = DB::table('ai_question_sets')->insertGetId(['course_offering_id' => $this->offering, 'created_by' => $this->student->id, 'source_document_ids' => '[]', 'settings' => '{}', 'status' => 'PRACTICE_PUBLISHED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_practice_attempts')->insert(['question_set_id' => $set, 'user_id' => $this->student->id, 'score' => 1, 'total' => 10, 'answers' => '[]', 'created_at' => now()->subDays(20), 'updated_at' => now()]);
        DB::table('students')->where('id', $this->studentId)->update(['current_cgpa' => 1.2]);
        $fee = FeeType::query()->create(['name' => "Fee {$this->u}", 'category' => 'TUITION', 'amount' => 50000, 'is_active' => true, 'is_mandatory' => true, 'student_type' => 'ALL', 'session_id' => $this->sessionId]);
        DB::table('invoices')->insert(['user_id' => $this->student->id, 'student_id' => $this->studentId, 'session_id' => $this->sessionId, 'invoice_number' => "INV{$this->u}", 'fee_type_id' => $fee->id,
            'amount' => 50000, 'amount_paid' => 0, 'due_date' => now()->subDays(40), 'status' => 'OVERDUE', 'issued_by' => $this->superAdmin->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_events_are_stored_without_query_strings_and_respect_opt_out(): void
    {
        $this->actingAs($this->student, 'api')->postJson('/api/v1/insights/events', ['sessionKey' => 'abc', 'events' => [
            ['type' => 'PAGE_VIEW', 'name' => '/student/fees/42?ref=email'],
            ['type' => 'SEARCH', 'name' => '/student/courses', 'meta' => ['q' => 'economics', 'bad key!' => 'x']],
        ]])->assertOk()->assertJsonPath('data.stored', 2);
        $this->assertSame('/student/fees/:id', DB::table('insight_events')->where('user_id', $this->student->id)->where('type', 'PAGE_VIEW')->value('name'));
        $this->assertSame(['q' => 'economics'], json_decode(DB::table('insight_events')->where('user_id', $this->student->id)->where('type', 'SEARCH')->value('meta'), true));

        $this->actingAs($this->student, 'api')->putJson('/api/v1/insights/me/preferences', ['personalization' => false])->assertOk();
        $this->actingAs($this->student, 'api')->postJson('/api/v1/insights/events', ['events' => [['type' => 'PAGE_VIEW', 'name' => '/student/results']]])->assertJsonPath('data.stored', 0);
        $this->actingAs($this->student, 'api')->getJson('/api/v1/insights/me')->assertOk()->assertJsonPath('data.personalization.enabled', false)->assertJsonPath('data.items', []);

        DB::table('insight_settings')->update(['tracking_enabled' => false]);
        $this->actingAs($this->tutor, 'api')->postJson('/api/v1/insights/events', ['events' => [['type' => 'PAGE_VIEW', 'name' => '/tutor']]])->assertJsonPath('data.stored', 0);
    }

    public function test_nightly_run_explains_risk_personalises_and_tutor_can_follow_up(): void
    {
        $this->struggling();
        $summary = app(InsightEngine::class)->run();
        $this->assertGreaterThanOrEqual(1, $summary['profiles']);

        $course = DB::table('insight_predictions')->where('user_id', $this->student->id)->where('kind', 'COURSE_RISK')->where('subject_id', $this->offering)->first();
        $this->assertNotNull($course);
        $this->assertSame('HIGH', $course->level);
        $reasons = array_column(json_decode($course->reasons, true), 'text');
        $this->assertContains('Continuous assessment is in the lower part of the class', $reasons);
        $this->assertSame('FEE_RISK', DB::table('insight_predictions')->where('user_id', $this->student->id)->where('kind', 'FEE_RISK')->value('kind'));

        $profile = DB::table('insight_profiles')->where('user_id', $this->student->id)->first();
        $this->assertStringContainsString($this->courseCode, (string) $profile->summary);

        // Student: next steps with reasons, never a risk score.
        $me = $this->actingAs($this->student, 'api')->getJson('/api/v1/insights/me')->assertOk();
        $keys = array_column($me->json('data.items'), 'key');
        $this->assertContains('fees', $keys);
        $this->assertContains('practice:'.$this->offering, $keys);
        foreach ($me->json('data.items') as $item) $this->assertArrayNotHasKey('score', $item, 'students never see a risk score');
        $this->actingAs($this->student, 'api')->postJson('/api/v1/insights/me/feedback', ['key' => 'fees', 'action' => 'NOT_HELPFUL'])->assertOk();
        $this->assertNotContains('fees', array_column($this->actingAs($this->student, 'api')->getJson('/api/v1/insights/me')->json('data.items'), 'key'));

        // Tutor of the course sees the student with reasons and can record a follow-up; other students cannot.
        $list = $this->actingAs($this->tutor, 'api')->getJson('/api/v1/insights/tutor/at-risk')->assertOk()->json('data');
        $this->assertSame($this->student->id, $list[0]['student']['userId']);
        $this->assertNotEmpty($list[0]['reasons']);
        $this->actingAs($this->tutor, 'api')->postJson("/api/v1/insights/predictions/{$course->id}/actions", ['action' => 'CONTACTED', 'note' => 'Called, booked a session'])->assertOk();
        $this->actingAs($this->outsider, 'api')->getJson('/api/v1/insights/tutor/at-risk')->assertForbidden();
        $this->actingAs($this->outsider, 'api')->postJson("/api/v1/insights/predictions/{$course->id}/actions", ['action' => 'DISMISSED'])->assertForbidden();
        $this->assertContains('at-risk', array_column($this->actingAs($this->tutor, 'api')->getJson('/api/v1/insights/me')->json('data.items'), 'key'));

        // The AI assistant receives the learner profile; not once the student opts out.
        $this->acceptPrivacy($this->student);
        $this->enableFeature('SUPPORT');
        $this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'How should I study?'])->assertOk()->streamedContent();
        $this->assertStringContainsString('learner_profile', json_encode(end($this->fake->calls)->system));
        $this->actingAs($this->student, 'api')->putJson('/api/v1/insights/me/preferences', ['personalization' => false])->assertOk();
        $this->actingAs($this->student, 'api')->post('/api/v1/ai/support/chat', ['message' => 'And now?'])->assertOk()->streamedContent();
        $this->assertStringNotContainsString('learner_profile', json_encode(end($this->fake->calls)->system));

        // Forget me.
        $this->actingAs($this->student, 'api')->deleteJson('/api/v1/insights/me/data')->assertOk();
        $this->assertSame(0, DB::table('insight_predictions')->where('user_id', $this->student->id)->count());
    }

    public function test_outcomes_label_snapshots_and_a_better_model_replaces_the_default(): void
    {
        $this->struggling();
        app(InsightEngine::class)->run();
        $this->assertSame(1, DB::table('insight_training_rows')->where('kind', 'COURSE_RISK')->where('user_id', $this->student->id)->count());

        // The result is published as a fail: the next run labels the snapshot.
        $offering = DB::table('course_offerings')->find($this->offering);
        DB::table('grades')->where('student_id', $this->studentId)->where('course_id', $offering->course_id)->update(['grade_point' => 0, 'published_at' => now()]);
        app(InsightEngine::class)->run(now()->addDay());
        $this->assertSame(1, (int) DB::table('insight_training_rows')->where('kind', 'COURSE_RISK')->where('user_id', $this->student->id)->value('label'));

        // With enough real outcomes, training learns and promotes a better model.
        DB::table('insight_training_rows')->where('kind', 'COURSE_RISK')->delete();
        mt_srand(7);
        $rows = [];
        for ($i = 0; $i < 400; $i++) {
            // At this (imaginary) school, heavy last-minute activity goes with failing:
            // the opposite of the starting assumption, so only learning can find it.
            $activity = mt_rand(0, 100) / 100;
            $p = 1 / (1 + exp(-(-0.5 + 5 * ($activity - 0.5))));
            $rows[] = ['kind' => 'COURSE_RISK', 'user_id' => 900000 + $i, 'subject_id' => 1, 'features' => json_encode(['practice_avg' => 0.6, 'prior_gpa' => 0.5, 'ca_rank' => 0.5, 'practice_none' => 0, 'course_activity' => $activity, 'days_inactive' => 0.2, 'carryover' => 0.1]),
                'label' => mt_rand(0, 1000) / 1000 < $p ? 1 : 0, 'snapshot_on' => now()->toDateString()];
        }
        DB::table('insight_training_rows')->insert($rows);
        $result = app(ExplainableModel::class)->train('COURSE_RISK', 200);
        $this->assertSame('PROMOTED', $result['status'], $result['message']);
        $this->assertGreaterThan(0.7, $result['metrics']['auc']);
        $active = DB::table('insight_models')->where('kind', 'COURSE_RISK')->where('status', 'ACTIVE')->first();
        $this->assertSame('TRAINED', $active->source);
        $this->assertGreaterThan(0, json_decode($active->weights, true)['weights']['course_activity'], 'the model follows the data, not the starting assumption');

        $this->assertSame('WAITING', app(ExplainableModel::class)->train('FEE_RISK', 200)['status']);
    }

    public function test_super_admin_monitoring_and_settings(): void
    {
        $this->struggling();
        $this->actingAs($this->student, 'api')->getJson('/api/v1/insights/admin/overview')->assertForbidden();
        $this->actingAs($this->superAdmin, 'api')->postJson('/api/v1/insights/admin/run')->assertOk()->assertJsonStructure(['data' => ['profiles', 'predictions', 'seconds']]);
        $overview = $this->actingAs($this->superAdmin, 'api')->getJson('/api/v1/insights/admin/overview')->assertOk();
        $this->assertCount(3, $overview->json('data.models'));
        $this->assertNotEmpty($overview->json('data.topReasons'));
        $this->assertNotEmpty($this->actingAs($this->superAdmin, 'api')->getJson('/api/v1/insights/admin/at-risk?kind=FEE_RISK')->json('data'));
        $this->actingAs($this->superAdmin, 'api')->putJson('/api/v1/insights/admin/settings', ['tracking_enabled' => false, 'event_retention_days' => 90])->assertOk()->assertJsonPath('data.event_retention_days', 90);
        $this->actingAs($this->superAdmin, 'api')->putJson('/api/v1/insights/admin/settings', ['event_retention_days' => 5])->assertStatus(422);
    }
}
