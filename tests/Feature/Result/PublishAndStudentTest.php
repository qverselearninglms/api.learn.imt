<?php

namespace Tests\Feature\Result;

use App\Models\Result\Grade;
use App\Models\Result\ResultPolicy;
use App\Models\Result\ResultSheet;
use App\Modules\Result\Jobs\NotifyResultsPublishedJob;
use App\Modules\Result\Jobs\RecomputeAggregatesJob;
use Illuminate\Support\Facades\Bus;

class PublishAndStudentTest extends ResultTestCase
{
    /** Pulls, submits (as a HOD) and approves (as an admin) so every row is APPROVED. */
    private function approvedSheet(): array
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $hod = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $hod->id]);
        $approver = $this->makeUser('admin');
        $o = $this->base("/offerings/{$this->offering->id}");
        $this->actingAs($hod, 'api')->postJson("$o/submit")->assertOk();
        $this->actingAs($approver, 'api')->postJson("$o/approve")->assertOk();

        return [$this->makeUser('admin'), $approver];
    }

    public function test_publish_is_scoped_idempotent_and_queues_aggregates_and_notifications(): void
    {
        [$publisher] = $this->approvedSheet();

        // B24.3 — c has no marks at all (total_score null): candidates() now excludes them
        // entirely, so approved/wouldPublish count 2 (a, b), not 3.
        $preview = $this->actingAs($publisher, 'api')->getJson($this->base('/publish/preview?semesterId='.$this->semester->id))->assertOk()->json('data');
        $this->assertSame([2, 2, 0, 0, false], [$preview['programs'][0]['approved'], $preview['programs'][0]['wouldPublish'], $preview['programs'][0]['wouldWithhold'], $preview['sheetsNotApproved'], $preview['feeGateEnabled']]);

        $res = $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        $this->assertSame([$this->semester->id, 2, 0, 1], [$res['semesterId'], $res['published'], $res['withheld'], $res['sheetsAffected']]);
        // c's row is never published (no marks), so the sheet's lowest-rank status stays
        // APPROVED, not PUBLISHED — same "not fully published" rule the fee-gate test below uses.
        $this->assertSame('APPROVED', ResultSheet::query()->where('course_offering_id', $this->offering->id)->value('status'));
        $this->assertNotNull($this->gradeOf('a')->published_at);
        $this->assertSame($publisher->id, $this->gradeOf('a')->published_by);
        Bus::assertDispatchedAfterResponse(RecomputeAggregatesJob::class, 1);
        Bus::assertDispatchedAfterResponse(NotifyResultsPublishedJob::class, 1);

        // publishing again publishes nothing
        $again = $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        $this->assertSame([0, 0, 0], [$again['published'], $again['withheld'], $again['sheetsAffected']]);
        Bus::assertDispatchedAfterResponse(RecomputeAggregatesJob::class, 1);
    }

    public function test_only_publishers_in_scope_can_publish(): void
    {
        $this->approvedSheet();
        $this->actingAs($this->makeUser('hod'), 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertForbidden();
        $this->actingAs($this->makeUser('dean'), 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertForbidden();

        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $res = $this->actingAs($this->makeUser('admin', [], $other->id), 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        $this->assertSame(0, $res['published']);                                             // out of scope: filtered, not an error
        $this->assertSame(['APPROVED'], Grade::query()->where('course_id', $this->course->id)->pluck('status')->unique()->all());
    }

    public function test_fee_gate_withholds_an_indebted_student_and_a_later_publish_picks_them_up(): void
    {
        ResultPolicy::forMajorProgram($this->mp->id)->update(['fee_gate_enabled' => true]);
        [$publisher] = $this->approvedSheet();
        $invoice = $this->makeMandatoryInvoice($this->students['b'], 'PARTIALLY_PAID');

        // B24.3 — c (no marks) is excluded from candidates() entirely now, so approved is 2 (a, b) not 3.
        $preview = $this->actingAs($publisher, 'api')->getJson($this->base('/publish/preview?semesterId='.$this->semester->id))->assertOk()->json('data');
        $this->assertSame([2, 1, 1, true], [$preview['programs'][0]['approved'], $preview['programs'][0]['wouldPublish'], $preview['programs'][0]['wouldWithhold'], $preview['feeGateEnabled']]);

        $summary = $this->actingAs($publisher, 'api')->getJson($this->base('/offerings'))->json('data.0');
        $this->assertSame(1, $summary['withheldCount']);

        $res = $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        // B24.3 — only a publishes; b is fee-gate withheld, c has no marks so is never a candidate.
        $this->assertSame([1, 1], [$res['published'], $res['withheld']]);
        $this->assertSame('APPROVED', $this->gradeOf('b')->status);
        $this->assertSame('APPROVED', ResultSheet::query()->where('course_offering_id', $this->offering->id)->value('status'));   // not fully published

        // b's own status endpoint: withheld
        $this->assertEquals(['published' => false, 'withheld' => true, 'reason' => 'OUTSTANDING_FEES'] + ['semesterId' => $this->semester->id],
            $this->actingAs($this->students['b']->user, 'api')->getJson($this->base('/students/me/result-status?semesterId='.$this->semester->id))->assertOk()->json('data'));

        // invoice cleared -> the next publish picks b up
        $invoice->update(['status' => 'PAID']);
        $next = $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        $this->assertSame([1, 0, 1], [$next['published'], $next['withheld'], $next['sheetsAffected']]);
        $this->assertSame('PUBLISHED', $this->gradeOf('b')->status);
        // c still has no marks and is still never a candidate, so the sheet stays APPROVED
        // (its lowest-rank status) even though every gradeable student is now published.
        $this->assertSame('APPROVED', ResultSheet::query()->where('course_offering_id', $this->offering->id)->value('status'));
    }

    public function test_fee_gate_off_never_withholds(): void
    {
        [$publisher] = $this->approvedSheet();
        $this->makeMandatoryInvoice($this->students['b']);
        $res = $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk()->json('data');
        // B24.3 — c has no marks, so is never a publish candidate even with the fee gate off.
        $this->assertSame([2, 0], [$res['published'], $res['withheld']]);
    }

    public function test_students_only_ever_get_the_published_student_shape(): void
    {
        [$publisher] = $this->approvedSheet();
        $student = $this->students['a'];
        $me = $this->actingAs($student->user, 'api');

        // approved-but-unpublished: nothing visible, status says not published
        $me->getJson($this->base('/grades/student/'.$student->id))->assertOk()->assertExactJson(['data' => []]);
        $me->getJson($this->base('/grades/'.$this->gradeOf('a')->id))->assertNotFound();
        $this->assertEquals(['published' => false, 'withheld' => false, 'reason' => null, 'semesterId' => $this->semester->id],
            $me->getJson($this->base('/students/me/result-status?semesterId='.$this->semester->id))->json('data'));

        $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk();

        $rows = $this->actingAs($student->user, 'api')->getJson($this->base('/grades/student/'.$student->id))->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertEqualsCanonicalizing(['id', 'courseCode', 'courseTitle', 'creditUnits', 'semesterId', 'semesterName', 'academicSession', 'caScore', 'examScore', 'totalScore', 'grade', 'gradePoint', 'publishedAt'], array_keys($rows[0]));
        $this->assertEquals([23, 56, 79, 'A'], [$rows[0]['caScore'], $rows[0]['examScore'], $rows[0]['totalScore'], $rows[0]['grade']]);
        $this->assertTrue($this->actingAs($student->user, 'api')->getJson($this->base('/students/me/result-status?semesterId='.$this->semester->id))->json('data.published'));

        // another student's record is not reachable
        $this->actingAs($student->user, 'api')->getJson($this->base('/grades/student/'.$this->students['b']->id))->assertForbidden();
        $this->actingAs($student->user, 'api')->getJson($this->base('/grades'))->assertForbidden();
    }

    public function test_tutor_can_no_longer_write_scores_through_any_route(): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $tutor = $this->makeUser('tutor');
        $lecturer = \App\Models\User\Lecturer::query()->create(['user_id' => $tutor->id, 'staff_number' => 'S'.$this->uniq(), 'designation' => 'Lecturer']);
        \App\Models\Course\CourseOfferingLecturer::query()->create(['offering_id' => $this->offering->id, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);
        $gid = $this->gradeOf('a')->id;
        $t = $this->actingAs($tutor, 'api');

        $t->postJson($this->base('/grades'), ['studentId' => $this->students['a']->id, 'courseId' => $this->course->id, 'semesterId' => $this->semester->id, 'caScore' => 20, 'examScore' => 50])->assertForbidden();
        $t->postJson($this->base('/grades/bulk'), ['courseId' => $this->course->id, 'semesterId' => $this->semester->id, 'grades' => [['studentId' => $this->students['a']->id, 'caScore' => 1, 'examScore' => 1]]])->assertForbidden();
        $t->patchJson($this->base("/grades/$gid"), ['caScore' => 30])->assertForbidden();
        $t->patchJson($this->base("/grades/$gid/submit"))->assertForbidden();
        $t->patchJson($this->base("/grades/$gid/adjust"), ['component' => 'CA', 'mode' => 'ADD', 'value' => 1, 'reason' => 'trying to sneak marks'])->assertForbidden();
        $t->postJson($this->base("/grades/$gid/amend"), ['component' => 'CA', 'mode' => 'ADD', 'value' => 1, 'reason' => 'trying to sneak marks'])->assertForbidden();
        $t->patchJson($this->base("/grades/$gid/approve"))->assertForbidden();
        $this->assertSame(23.0, (float) $this->gradeOf('a')->ca_score);

        // read is allowed on own offering, raw only
        $g = $t->getJson($this->base('/grades/course/'.$this->course->id.'/semester/'.$this->semester->id))->assertOk()->json('data');
        $this->assertCount(3, $g);
        $this->assertNull($g[0]['totalScore']);
    }

    public function test_super_admin_can_amend_a_published_grade_and_it_queues_recompute_and_notice(): void
    {
        [$publisher] = $this->approvedSheet();
        $this->actingAs($publisher, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk();
        Bus::assertDispatchedAfterResponse(RecomputeAggregatesJob::class, 1);
        $gid = $this->gradeOf('a')->id;

        $body = ['component' => 'EXAM', 'mode' => 'ADD', 'value' => 4, 'reason' => 'Script re-marked after appeal'];
        $this->actingAs($publisher, 'api')->postJson($this->base("/grades/$gid/amend"), $body)->assertForbidden();                       // admin is not enough
        $super = $this->makeUser('super_admin');
        $row = $this->actingAs($super, 'api')->postJson($this->base("/grades/$gid/amend"), $body)->assertOk()->json('data');
        $this->assertEquals([60, 83], [$row['exam'], $row['total']]);
        $this->assertSame('PUBLISHED', $this->gradeOf('a')->status);
        Bus::assertDispatchedAfterResponse(RecomputeAggregatesJob::class, 2);
        Bus::assertDispatchedAfterResponse(NotifyResultsPublishedJob::class, 2);

        // an unpublished grade cannot be amended
        $this->gradeOf('b')->update(['status' => 'APPROVED']);
        $this->actingAs($super, 'api')->postJson($this->base('/grades/'.$this->gradeOf('b')->id.'/amend'), $body)->assertStatus(409)->assertJsonPath('code', 'GRADE_NOT_PUBLISHED');
    }

    public function test_super_admin_legacy_create_still_works_and_is_marked_manual(): void
    {
        $super = $this->makeUser('super_admin');
        $res = $this->actingAs($super, 'api')->postJson($this->base('/grades'), ['studentId' => $this->students['a']->id, 'courseId' => $this->course->id, 'semesterId' => $this->semester->id, 'caScore' => 20, 'examScore' => 50])->assertCreated()->json('data');
        $this->assertSame('MANUAL', $res['source']);
        $this->assertSame('MANUAL', $this->gradeOf('a')->source);
    }
}
