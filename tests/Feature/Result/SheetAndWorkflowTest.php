<?php

namespace Tests\Feature\Result;

use App\Models\Result\ResultSheet;

class SheetAndWorkflowTest extends ResultTestCase
{
    private function pulled(bool $unmapped = false): void
    {
        $this->fakeMoodle($this->standardCells(), $unmapped);
        $this->pull();
    }

    private function sheetPath(string $suffix = ''): string
    {
        return $this->base("/offerings/{$this->offering->id}{$suffix}");
    }

    public function test_offerings_list_and_sheet_for_admin(): void
    {
        $this->pulled();
        $admin = $this->makeUser('admin');

        $list = $this->actingAs($admin, 'api')->getJson($this->base('/offerings?semesterId='.$this->semester->id))->assertOk()->json();
        $this->assertSame(1, $list['meta']['total']);
        $this->assertSame(1, $list['meta']['totalPages']);
        $row = $list['data'][0];
        $this->assertSame([$this->offering->id, 'DRAFT', 3, 2, 0], [$row['offeringId'], $row['status'], $row['studentCount'], $row['missingCount'], $row['driftCount']]);
        $this->assertSame($this->mp->id, $row['majorProgramId']);

        $sheet = $this->actingAs($admin, 'api')->getJson($this->sheetPath('/sheet?include=items'))->assertOk()->json('data');
        $this->assertCount(3, $sheet['rows']);
        $a = collect($sheet['rows'])->firstWhere('studentId', $this->students['a']->id);
        $this->assertSame([23, 56, 79, 30, 70, 'A'], [$a['ca'], $a['exam'], $a['total'], $a['caMax'], $a['examMax'], $a['grade']]);
        $this->assertCount(3, $a['items']);
        $b = collect($sheet['rows'])->firstWhere('studentId', $this->students['b']->id);
        $this->assertSame(['Assignment'], $b['missingItems']);
    }

    public function test_tutor_sees_only_raw_fields_of_their_own_offering(): void
    {
        $this->pulled();
        $tutor = $this->makeUser('tutor');
        $lecturer = \App\Models\User\Lecturer::query()->create(['user_id' => $tutor->id, 'staff_number' => 'S'.$this->uniq(), 'designation' => 'Lecturer']);
        \App\Models\Course\CourseOfferingLecturer::query()->create(['offering_id' => $this->offering->id, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);

        $sheet = $this->actingAs($tutor, 'api')->getJson($this->sheetPath('/sheet'))->assertOk()->json('data');
        $a = collect($sheet['rows'])->firstWhere('studentId', $this->students['a']->id);
        $this->assertSame([23, 56], [$a['rawCa'], $a['rawExam']]);
        foreach (['ca', 'exam', 'total', 'grade', 'gradePoint'] as $k) {
            $this->assertNull($a[$k], "tutor must not see $k");
        }
        $this->assertSame(0, $a['adjustmentTotal']);

        $this->actingAs($tutor, 'api')->getJson($this->base('/offerings?mine=1'))->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($tutor, 'api')->getJson($this->sheetPath('/adjustments'))->assertForbidden();
    }

    public function test_a_tutor_of_another_offering_gets_404_and_lists_are_silently_filtered(): void
    {
        $this->pulled();
        $stranger = $this->makeUser('tutor');
        \App\Models\User\Lecturer::query()->create(['user_id' => $stranger->id, 'staff_number' => 'S'.$this->uniq(), 'designation' => 'Lecturer']);

        $this->actingAs($stranger, 'api')->getJson($this->sheetPath('/sheet'))->assertNotFound();
        $this->actingAs($stranger, 'api')->getJson($this->base('/offerings'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_admin_scoped_to_another_major_program_gets_404(): void
    {
        $this->pulled();
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $admin = $this->makeUser('admin', [], $other->id);

        $this->actingAs($admin, 'api')->getJson($this->sheetPath('/sheet'))->assertNotFound();
        $this->actingAs($admin, 'api')->getJson($this->base('/offerings'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_hod_and_dean_are_scoped_by_department_and_faculty_leadership(): void
    {
        $this->pulled();
        $hod = $this->makeUser('hod');
        $dean = $this->makeUser('dean');
        $outsider = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $hod->id]);
        $this->dept->faculty->update(['dean_user_id' => $dean->id]);

        $this->actingAs($hod, 'api')->getJson($this->sheetPath('/sheet'))->assertOk();
        $this->actingAs($dean, 'api')->getJson($this->sheetPath('/sheet'))->assertOk();
        $this->actingAs($outsider, 'api')->getJson($this->sheetPath('/sheet'))->assertNotFound();
    }

    public function test_user_without_the_permission_gets_403(): void
    {
        $this->pulled();
        $this->actingAs($this->makeUser('student'), 'api')->getJson($this->sheetPath('/sheet'))->assertForbidden();
        $this->actingAs($this->makeUser('tutor'), 'api')->postJson($this->sheetPath('/submit'))->assertForbidden();
    }

    public function test_item_mapping_recomputes_rows_and_is_blocked_outside_draft(): void
    {
        $this->pulled(unmapped: true);
        $admin = $this->makeUser('admin');

        $items = $this->actingAs($admin, 'api')->getJson($this->sheetPath('/grade-items'))->assertOk()->json('data');
        $this->assertSame('UNMAPPED', collect($items)->firstWhere('moodleGradeItemId', 104)['component']);
        $this->assertSame('IDNUMBER', collect($items)->firstWhere('moodleGradeItemId', 101)['source']);

        $res = $this->actingAs($admin, 'api')->patchJson($this->sheetPath('/grade-items/104'), ['component' => 'CA'])->assertOk()->json('data');
        $this->assertSame(['CA', 'MANUAL'], [$res['component'], $res['source']]);
        // Misc (5) is now a CA item: a = (8+15)/(35) * 30 = 19.71
        $this->assertSame(19.71, (float) $this->gradeOf('a')->raw_ca_score);
        $this->assertSame(0, (int) ResultSheet::query()->where('course_offering_id', $this->offering->id)->value('unmapped_item_count'));

        $this->actingAs($admin, 'api')->patchJson($this->sheetPath('/grade-items/104'), ['component' => 'BAD'])->assertStatus(422);
        $this->actingAs($admin, 'api')->patchJson($this->sheetPath('/grade-items/9999'), ['component' => 'CA'])->assertNotFound();

        ResultSheet::query()->where('course_offering_id', $this->offering->id)->update(['status' => 'SUBMITTED']);
        $this->actingAs($admin, 'api')->patchJson($this->sheetPath('/grade-items/104'), ['component' => 'EXAM'])->assertStatus(409)->assertJsonPath('code', 'SHEET_NOT_DRAFT');
    }

    public function test_full_workflow_with_guards_and_separation_of_duties(): void
    {
        $this->pulled(unmapped: true);
        $submitter = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $submitter->id]);
        $approver = $this->makeUser('admin');

        // unmapped item blocks submit
        $this->actingAs($submitter, 'api')->postJson($this->sheetPath('/submit'))->assertStatus(409)->assertJsonPath('code', 'UNMAPPED_ITEMS');
        $this->actingAs($approver, 'api')->patchJson($this->sheetPath('/grade-items/104'), ['component' => 'EXCLUDED'])->assertOk();

        // approve before submit -> 409
        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/approve'))->assertStatus(409)->assertJsonPath('code', 'INVALID_SHEET_STATE');

        $this->actingAs($submitter, 'api')->postJson($this->sheetPath('/submit'))->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->assertSame(['SUBMITTED'], \App\Models\Result\Grade::query()->where('course_id', $this->course->id)->pluck('status')->unique()->all());
        $this->actingAs($submitter, 'api')->postJson($this->sheetPath('/submit'))->assertStatus(409);

        // reject needs remarks
        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/reject'), [])->assertStatus(422)->assertJsonValidationErrors('remarks');
        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/reject'), ['remarks' => 'Check CA marks'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->actingAs($submitter, 'api')->postJson($this->sheetPath('/submit'))->assertOk();

        // the submitter (even with results.approve) cannot approve their own submission
        $submitter->roles()->attach(\App\Models\Auth\Role::query()->where('name', 'admin')->value('id'));
        $this->actingAs($submitter->fresh(), 'api')->postJson($this->sheetPath('/approve'))->assertForbidden()->assertJsonPath('code', 'SEPARATION_OF_DUTIES');

        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/approve'), ['remarks' => 'ok'])->assertOk()->assertJsonPath('data.status', 'APPROVED');

        // reopen: reason required, admin permission, returns to DRAFT
        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/reopen'), [])->assertStatus(422);
        $this->actingAs($this->makeUser('hod'), 'api')->postJson($this->sheetPath('/reopen'), ['reason' => 'fix things'])->assertForbidden();
        $this->actingAs($approver, 'api')->postJson($this->sheetPath('/reopen'), ['reason' => 'Late CA correction'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->assertSame(['DRAFT'], \App\Models\Result\Grade::query()->where('course_id', $this->course->id)->pluck('status')->unique()->all());

        $this->assertGreaterThanOrEqual(5, \App\Models\Audit\AuditLog::query()->where('entity_type', 'ResultSheet')->count());
    }

    public function test_submit_is_blocked_by_an_unresolved_scheme_and_by_pending_adjustments(): void
    {
        $this->pulled();
        $admin = $this->makeUser('admin');

        \App\Models\Result\GradeAdjustmentBatch::query()->create(['course_offering_id' => $this->offering->id, 'type' => 'ADD_MARKS', 'component' => 'CA', 'value' => 2, 'target' => 'ALL', 'reason' => 'pending batch here', 'status' => 'PENDING_APPROVAL', 'created_by' => $admin->id, 'creator_role' => 'HOD']);
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/submit'))->assertStatus(409)->assertJsonPath('code', 'PENDING_ADJUSTMENTS');
        \App\Models\Result\GradeAdjustmentBatch::query()->delete();

        \App\Models\Result\ResultPolicy::forMajorProgram($this->mp->id)->update(['default_grading_scheme_id' => null]);
        $this->pull();
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/submit'))->assertStatus(409)->assertJsonPath('code', 'SCHEME_UNRESOLVED');
    }

    /**
     * B24.1 — live bug: SOC 101 was submitted, approved and published AFTER its semester was
     * locked. Locking must freeze the whole submit -> approve -> publish -> adjust pipeline.
     */
    public function test_a_locked_semester_freezes_submit_approve_publish_and_adjustments(): void
    {
        $this->pulled();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/submit'))->assertOk();
        $this->actingAs($this->makeUser('admin'), 'api')->postJson($this->sheetPath('/approve'))->assertOk();

        $this->semester->update(['locked_at' => now(), 'locked_by' => $admin->id]);

        // reopen (a sheet transition) is frozen too. Backend brief item 2
        // (2026-09-28) moved every SEMESTER_LOCKED throw from 409 to 423 —
        // this test predates that change.
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/reopen'), ['reason' => 'trying after lock'])
            ->assertStatus(423)->assertJsonPath('code', 'SEMESTER_LOCKED');

        // publish is frozen even though the sheet was already APPROVED before the lock.
        $this->actingAs($admin, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))
            ->assertStatus(423)->assertJsonPath('code', 'SEMESTER_LOCKED');

        $this->assertSame(['APPROVED'], \App\Models\Result\Grade::query()->where('course_id', $this->course->id)->pluck('status')->unique()->all());

        // a fresh semester+offering, still in DRAFT, is frozen at submit() too (not just later steps).
        $this->semester->update(['locked_at' => null, 'locked_by' => null]);
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/reopen'), ['reason' => 'unlock to reset'])->assertOk();
        $this->semester->update(['locked_at' => now(), 'locked_by' => $admin->id]);
        $this->actingAs($admin, 'api')->postJson($this->sheetPath('/submit'))->assertStatus(423)->assertJsonPath('code', 'SEMESTER_LOCKED');
    }
}
