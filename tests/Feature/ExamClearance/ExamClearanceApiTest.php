<?php

namespace Tests\Feature\ExamClearance;

use App\Models\Academic\MajorProgram;
use App\Modules\ExamClearance\Models\ExamClearanceOverride;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** docs/two-phase-progression/API_CONTRACTS.md §6 — endpoints, permissions and major-program scoping. */
class ExamClearanceApiTest extends TestCase
{
    use BuildsExamClearanceWorld;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    public function test_student_sees_their_own_clearance_for_the_active_semester(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 30000);

        $res = $this->actingAs($student->user, 'api')->getJson('/api/v1/me/exam-clearance')->assertOk();

        $res->assertJsonPath('data.status', 'NOT_CLEARED')
            ->assertJsonPath('data.semester.id', $this->first->id)
            ->assertJsonPath('data.rule', 'PART_PAYMENT')
            ->assertJsonPath('data.amount_to_clear', '20000.00')
            ->assertJsonPath('data.session_tuition.amount', '100000.00')
            ->assertJsonPath('data.override', null)
            ->assertJsonPath('data.lms_locked', false)
            ->assertJsonStructure(['data' => ['student' => ['id', 'name', 'reg_number', 'level', 'program'], 'semester' => ['id', 'name', 'session_name', 'is_last_in_session'],
                'status', 'rule', 'required_percent', 'paid_percent', 'session_tuition' => ['amount', 'paid', 'balance'], 'amount_to_clear', 'prior_outstanding', 'reasons', 'override', 'lms_locked']]);

        $this->actingAs($student->user, 'api')->getJson("/api/v1/me/exam-clearance?semester_id={$this->second->id}")
            ->assertOk()->assertJsonPath('data.rule', 'FULL_PAYMENT');
    }

    public function test_me_is_students_only_and_404_without_an_active_semester(): void
    {
        $this->actingAs($this->staff('admin'), 'api')->getJson('/api/v1/me/exam-clearance')->assertForbidden();

        $student = $this->makeStudent();
        $this->first->update(['is_active' => false]);
        $this->actingAs($student->user, 'api')->getJson('/api/v1/me/exam-clearance')->assertNotFound();
    }

    public function test_admin_endpoints_need_the_permission(): void
    {
        $student = $this->makeStudent();
        $hod = $this->staff('hod');

        $this->actingAs($hod, 'api')->getJson("/api/v1/students/{$student->id}/exam-clearance?semester_id={$this->first->id}")->assertForbidden();
        $this->actingAs($hod, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}")->assertForbidden();
        $this->actingAs($student->user, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}")->assertForbidden();

        // Bursary may view but not override or sync.
        $bursary = $this->staff('bursary');
        $this->actingAs($bursary, 'api')->getJson("/api/v1/students/{$student->id}/exam-clearance?semester_id={$this->first->id}")->assertOk();
        $this->actingAs($bursary, 'api')->postJson('/api/v1/exam-clearance/overrides', ['student_id' => $student->id, 'semester_id' => $this->first->id, 'reason' => 'Scholarship pending'])->assertForbidden();
        $this->actingAs($bursary, 'api')->postJson('/api/v1/exam-clearance/lms-sync', ['semester_id' => $this->first->id])->assertForbidden();
        $this->actingAs($this->staff('director'), 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}")->assertOk();
    }

    public function test_scoped_admins_only_reach_their_major_program(): void
    {
        $student = $this->makeStudent();
        $other = MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other MP']);
        $outsider = $this->staff('admin', $other->id);

        $this->actingAs($outsider, 'api')->getJson("/api/v1/students/{$student->id}/exam-clearance?semester_id={$this->first->id}")->assertForbidden();
        $this->actingAs($outsider, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}&major_program_id={$this->mp->id}")->assertForbidden();
        $this->actingAs($outsider, 'api')->postJson('/api/v1/exam-clearance/overrides', ['student_id' => $student->id, 'semester_id' => $this->first->id, 'reason' => 'Nope'])->assertForbidden();
        // Without a filter, a scoped admin's list only holds their own major program's students.
        $this->actingAs($outsider, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}")->assertOk()->assertJsonPath('meta.total', 0);

        $insider = $this->staff('admin', $this->mp->id);
        $this->actingAs($insider, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}")->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_list_shape_summary_and_filters(): void
    {
        $paid = $this->makeStudent();
        $this->invoice($paid, 100000, 100000);
        $owing = $this->makeStudent();
        $this->invoice($owing, 100000, 0);
        $admin = $this->staff('admin');

        $res = $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}&major_program_id={$this->mp->id}&limit=1")->assertOk();
        $res->assertJsonPath('meta.total', 2)->assertJsonPath('meta.limit', 1)->assertJsonPath('meta.totalPages', 2)
            ->assertJsonPath('summary.cleared', 1)->assertJsonPath('summary.not_cleared', 1)
            ->assertJsonCount(1, 'data');

        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}&major_program_id={$this->mp->id}&status=NOT_CLEARED")
            ->assertOk()->assertJsonPath('data.0.student.id', $owing->id)->assertJsonPath('meta.total', 1);
        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}&major_program_id={$this->mp->id}&search={$paid->matric_number}")
            ->assertOk()->assertJsonPath('data.0.student.id', $paid->id)->assertJsonPath('meta.total', 1);
        // Semester defaults to the major program's active one.
        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance?major_program_id={$this->mp->id}")->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance?semester_id={$this->first->id}&status=BOGUS")->assertUnprocessable();
    }

    public function test_csv_export(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 0);

        $res = $this->actingAs($this->staff('admin'), 'api')->get("/api/v1/exam-clearance/export?semester_id={$this->first->id}&major_program_id={$this->mp->id}")->assertOk();
        self::assertStringStartsWith('text/csv', $res->headers->get('Content-Type'));
        $csv = $res->streamedContent();
        self::assertStringStartsWith('"Reg number",Name,Program', $csv);
        self::assertStringContainsString($student->matric_number, $csv);
        self::assertStringContainsString('NOT_CLEARED', $csv);
    }

    public function test_override_set_conflict_and_clear(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 0);
        $admin = $this->staff('admin');
        $payload = ['student_id' => $student->id, 'semester_id' => $this->first->id, 'reason' => 'Fees deferred by the bursar'];

        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/overrides', ['student_id' => $student->id, 'semester_id' => $this->first->id])->assertUnprocessable();

        $res = $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/overrides', $payload)->assertCreated();
        $res->assertJsonPath('data.status', 'OVERRIDDEN')->assertJsonPath('data.override.reason', 'Fees deferred by the bursar')
            ->assertJsonPath('data.override.created_by.id', $admin->id)->assertJsonPath('data.amount_to_clear', '0.00');
        $overrideId = $res->json('data.override.id');

        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/overrides', $payload)->assertStatus(409)->assertJsonPath('code', 'OVERRIDE_EXISTS');

        $this->actingAs($admin, 'api')->deleteJson("/api/v1/exam-clearance/overrides/{$overrideId}")->assertOk()
            ->assertJsonPath('data.status', 'NOT_CLEARED')->assertJsonPath('data.override', null);
        self::assertSoftDeleted('exam_clearance_overrides', ['id' => $overrideId]);
        self::assertSame($admin->id, (int) ExamClearanceOverride::withTrashed()->find($overrideId)->deleted_by);

        // Cleared once, it can be set again.
        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/overrides', $payload)->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'ExamClearanceOverride', 'entity_id' => $overrideId, 'action' => 'DELETE']);
    }

    public function test_lms_sync_refused_when_the_lock_is_off_and_queued_when_on(): void
    {
        $this->makeStudent();
        $admin = $this->staff('admin');
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('getCourseGroups')->andThrow(new \RuntimeException('Moodle is not configured'));
        });

        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-sync', ['semester_id' => $this->first->id])
            ->assertUnprocessable()->assertJsonPath('code', 'LMS_LOCK_DISABLED');
        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance/lms-sync?semester_id={$this->first->id}")
            ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.offerings.0.status', 'PENDING');

        $this->setPolicy(['exam_lms_lock_enabled' => true]);
        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-sync', ['semester_id' => $this->first->id, 'major_program_id' => $this->mp->id])
            ->assertStatus(202)->assertJsonPath('data.queued', true)->assertJsonPath('data.offerings', 1);

        // The request's terminate ran the deferred sync: no Moodle course for the offering → FAILED with a message.
        $this->actingAs($admin, 'api')->getJson("/api/v1/exam-clearance/lms-sync?semester_id={$this->first->id}")
            ->assertOk()->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.offerings.0.offering_id', $this->offeringFirst->id)
            ->assertJsonPath('data.offerings.0.status', 'FAILED');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'ExamClearanceLmsSync', 'entity_id' => $this->first->id, 'action' => 'SYNC']);
    }

    public function test_exam_timetable_my_carries_the_clearance(): void
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, 100000);

        $this->actingAs($student->user, 'api')->getJson('/api/v1/timetable/exams/my')->assertOk()
            ->assertJsonPath('exam_clearance.status', 'CLEARED')->assertJsonStructure(['data', 'exam_clearance']);
        $this->actingAs($this->staff('admin'), 'api')->getJson('/api/v1/timetable/exams/my')->assertOk()->assertJsonPath('exam_clearance', null);
    }
}
