<?php

namespace Tests\Feature\Result;

use App\Models\Result\GradeAdjustment;
use App\Models\Result\ResultPolicy;
use App\Models\Result\ResultSheet;

class AdjustmentTest extends ResultTestCase
{
    private function setUpSheet(?float $threshold = 5): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        ResultPolicy::forMajorProgram($this->mp->id)->update(['adjustment_approval_threshold' => $threshold]);
    }

    private function p(string $suffix = ''): string
    {
        return $this->base("/offerings/{$this->offering->id}/adjustments{$suffix}");
    }

    private function body(array $over = []): array
    {
        return $over + ['type' => 'ADD_MARKS', 'component' => 'CA', 'value' => 3, 'target' => 'ALL', 'reason' => 'Normalise a hard quiz set'];
    }

    private function hod(): \App\Models\User
    {
        $hod = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $hod->id]);

        return $hod;
    }

    public function test_preview_writes_nothing_and_reports_before_after(): void
    {
        $this->setUpSheet();
        $admin = $this->makeUser('admin');

        $data = $this->actingAs($admin, 'api')->postJson($this->p('/preview'), $this->body(['value' => 10]))->assertOk()->json('data');
        // a: CA 23 -> 30 (capped, +7); b: CA 10 -> 20; c: CA missing -> skipped for ADD_MARKS (selected but not applicable)
        $this->assertSame([2, 1, 1, false], [$data['affected'], $data['capped'], $data['skipped'], $data['requiresApproval']]);
        $this->assertNotEmpty($data['before']['distribution']);
        $this->assertSame(0, GradeAdjustment::query()->count());
        $this->assertSame(23.0, (float) $this->gradeOf('a')->ca_score);
        $rowA = collect($data['rows'])->firstWhere('gradeId', $this->gradeOf('a')->id);
        $this->assertSame([79, 86, true], [$rowA['before'], $rowA['after'], $rowA['capped']]);
    }

    public function test_admin_adjustment_applies_immediately_without_touching_raw(): void
    {
        $this->setUpSheet();
        $admin = $this->makeUser('admin');

        $res = $this->actingAs($admin, 'api')->postJson($this->p(), $this->body())->assertCreated()->json('data');
        $this->assertSame(['APPLIED', 2, 0, 'ADMIN'], [$res['status'], $res['affected'], $res['capped'], $res['creatorRole']]);

        $a = $this->gradeOf('a');
        $this->assertSame([23.0, 26.0, 82.0, 3.0], [(float) $a->raw_ca_score, (float) $a->ca_score, (float) $a->total_score, (float) $a->adjustment_total]);
        $this->assertSame('A', $a->gradeScale->grade);
        $this->assertSame(1, \App\Models\Audit\AuditLog::query()->where('entity_type', 'GradeAdjustmentBatch')->where('entity_id', $res['id'])->count());
    }

    public function test_hod_over_threshold_is_held_then_approved_by_someone_else(): void
    {
        $this->setUpSheet(threshold: 2);
        $hod = $this->hod();
        $admin = $this->makeUser('admin');

        $batch = $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['value' => 3]))->assertCreated()->json('data');
        $this->assertSame(['PENDING_APPROVAL', 'HOD'], [$batch['status'], $batch['creatorRole']]);
        $this->assertSame(23.0, (float) $this->gradeOf('a')->ca_score);                 // nothing applied yet

        // approvals queue is admin-only and shows it
        $this->actingAs($hod, 'api')->getJson($this->base('/adjustments'))->assertForbidden();
        $this->actingAs($admin, 'api')->getJson($this->base('/adjustments?status=PENDING_APPROVAL'))->assertOk()->assertJsonPath('meta.total', 1);

        // creator cannot approve their own batch
        $hod->roles()->attach(\App\Models\Auth\Role::query()->where('name', 'admin')->value('id'));
        $this->actingAs($hod->fresh(), 'api')->postJson($this->base("/adjustments/{$batch['id']}/approve"))->assertForbidden()->assertJsonPath('code', 'SEPARATION_OF_DUTIES');

        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$batch['id']}/approve"), ['note' => 'fine'])->assertOk()->assertJsonPath('data.status', 'APPLIED');
        $this->assertSame(26.0, (float) $this->gradeOf('a')->ca_score);
        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$batch['id']}/approve"))->assertStatus(409)->assertJsonPath('code', 'BATCH_NOT_PENDING');
    }

    public function test_hod_under_threshold_applies_immediately_and_reject_needs_a_note(): void
    {
        $this->setUpSheet(threshold: 5);
        $hod = $this->hod();
        $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['value' => 3]))->assertCreated()->assertJsonPath('data.status', 'APPLIED');

        ResultPolicy::forMajorProgram($this->mp->id)->update(['adjustment_approval_threshold' => 1]);
        $held = $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['value' => 4]))->assertCreated()->json('data');
        $this->assertSame('PENDING_APPROVAL', $held['status']);

        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$held['id']}/reject"), [])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$held['id']}/reject"), ['note' => 'Too generous'])->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame(26.0, (float) $this->gradeOf('a')->ca_score);
    }

    public function test_negative_add_is_admin_only_and_reason_min_length_is_enforced(): void
    {
        $this->setUpSheet(threshold: null);
        $hod = $this->hod();
        $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['value' => -2]))->assertForbidden()->assertJsonPath('code', 'NEGATIVE_ADJUSTMENT_FORBIDDEN');
        $this->actingAs($this->makeUser('admin'), 'api')->postJson($this->p(), $this->body(['value' => -2]))->assertCreated();
        $this->assertSame(21.0, (float) $this->gradeOf('a')->ca_score);

        $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['reason' => 'short']))->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($hod, 'api')->postJson($this->p(), $this->body(['target' => 'BELOW_TOTAL']))->assertStatus(422);
    }

    public function test_set_missing_only_touches_missing_and_revert_restores(): void
    {
        $this->setUpSheet();
        $admin = $this->makeUser('admin');

        $batch = $this->actingAs($admin, 'api')->postJson($this->p(), ['type' => 'SET_MISSING', 'component' => 'CA', 'value' => 12, 'target' => 'MISSING_ONLY', 'reason' => 'Awaiting resit script marks'])->assertCreated()->json('data');
        $this->assertSame(1, $batch['affected']);                                          // only c has no CA
        $this->assertSame(12.0, (float) $this->gradeOf('c')->ca_score);
        $this->assertSame(23.0, (float) $this->gradeOf('a')->ca_score);

        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$batch['id']}/revert"), [])->assertStatus(422);
        $this->actingAs($admin, 'api')->postJson($this->base("/adjustments/{$batch['id']}/revert"), ['reason' => 'Entered by mistake'])->assertOk()->assertJsonPath('data.status', 'REVERTED');
        $this->assertNull($this->gradeOf('c')->ca_score);
        $this->assertSame('REVERTED', GradeAdjustment::query()->where('batch_id', $batch['id'])->value('status'));

        $this->actingAs($admin, 'api')->postJson($this->p(), ['type' => 'SET_MISSING', 'component' => 'CA', 'value' => 5, 'target' => 'ALL', 'reason' => 'Nobody is missing CA now?'])->assertCreated();
        $this->actingAs($admin, 'api')->postJson($this->p(), $this->body(['target' => 'SELECTED', 'targetParams' => ['studentIds' => [999999]]]))->assertStatus(422);
    }

    public function test_adjustments_need_a_draft_sheet(): void
    {
        $this->setUpSheet();
        $admin = $this->makeUser('admin');
        ResultSheet::query()->where('course_offering_id', $this->offering->id)->update(['status' => 'SUBMITTED']);

        $this->actingAs($admin, 'api')->postJson($this->p(), $this->body())->assertStatus(409)->assertJsonPath('code', 'SHEET_NOT_DRAFT');
        $this->actingAs($admin, 'api')->patchJson($this->base("/grades/{$this->gradeOf('a')->id}/adjust"), ['component' => 'CA', 'mode' => 'ADD', 'value' => 1, 'reason' => 'One mark for effort'])->assertStatus(409);
    }

    public function test_single_row_adjustment_history_and_threshold(): void
    {
        $this->setUpSheet(threshold: 2);
        $admin = $this->makeUser('admin');
        $hod = $this->hod();
        $gid = $this->gradeOf('a')->id;

        $row = $this->actingAs($admin, 'api')->patchJson($this->base("/grades/$gid/adjust"), ['component' => 'EXAM', 'mode' => 'ADD', 'value' => 20, 'reason' => 'Marking scheme error found'])->assertOk()->json('data');
        $this->assertEquals([70, 23], [$row['exam'], $row['ca']]);      // exam 56 + 20 capped at 70 -> delta 14
        $this->assertSame(93.0, (float) $this->gradeOf('a')->total_score);

        $this->actingAs($hod, 'api')->patchJson($this->base("/grades/$gid/adjust"), ['component' => 'CA', 'mode' => 'ADD', 'value' => 3, 'reason' => 'Bonus above the threshold'])->assertForbidden()->assertJsonPath('code', 'ABOVE_APPROVAL_THRESHOLD');
        $this->actingAs($hod, 'api')->patchJson($this->base("/grades/$gid/adjust"), ['component' => 'CA', 'mode' => 'SET', 'value' => 3, 'reason' => 'SET on a present score'])->assertStatus(422);

        $hist = $this->actingAs($admin, 'api')->getJson($this->p())->assertOk()->json('data');
        $this->assertCount(1, $hist['singles']);
        $this->assertEquals(14.0, $hist['singles'][0]['appliedDelta']);
        $this->assertTrue($hist['singles'][0]['capped']);
    }

    public function test_out_of_scope_adjustment_is_404_and_tutor_is_403(): void
    {
        $this->setUpSheet();
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $this->actingAs($this->makeUser('admin', [], $other->id), 'api')->postJson($this->p(), $this->body())->assertNotFound();
        $this->actingAs($this->makeUser('tutor'), 'api')->postJson($this->p(), $this->body())->assertForbidden();
    }
}
