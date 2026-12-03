<?php

namespace Tests\Feature\Result;

/** BACKEND_DEVIATIONS A25 — a Department can hang directly off a Major Program. */
class DepartmentDirectAttachTest extends ResultTestCase
{
    public function test_department_without_faculty_carries_a_direct_major_program(): void
    {
        $admin = $this->makeUser('super_admin');
        $res = $this->actingAs($admin, 'api')->postJson('/api/v1/academic/departments', [
            'name' => 'Natural Sciences', 'code' => substr($this->uniq(), 0, 10), 'majorProgramId' => $this->mp->id,
        ])->assertCreated()->json('data');

        $this->assertNull($res['facultyId']);
        $this->assertSame($this->mp->id, $res['majorProgramId']);

        $ids = collect($this->actingAs($admin, 'api')->getJson('/api/v1/academic/departments?majorProgramId='.$this->mp->id)->json('data'))->pluck('id');
        $this->assertContains($res['id'], $ids);

        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $ids = collect($this->actingAs($admin, 'api')->getJson('/api/v1/academic/departments?majorProgramId='.$other->id)->json('data'))->pluck('id');
        $this->assertNotContains($res['id'], $ids);
    }

    public function test_faculty_and_parent_unit_are_mutually_exclusive_and_faculty_wins_the_major_program(): void
    {
        $admin = $this->makeUser('super_admin');
        $this->actingAs($admin, 'api')->postJson('/api/v1/academic/departments', [
            'name' => 'X', 'code' => substr($this->uniq(), 0, 10), 'facultyId' => $this->dept->faculty_id, 'parentAcademicUnitId' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors('parentAcademicUnitId');

        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $res = $this->actingAs($admin, 'api')->postJson('/api/v1/academic/departments', [
            'name' => 'Y', 'code' => substr($this->uniq(), 0, 10), 'facultyId' => $this->dept->faculty_id, 'majorProgramId' => $other->id,
        ])->assertCreated()->json('data');
        $this->assertSame($this->mp->id, $res['majorProgramId']);   // derived from the faculty, not the client's value
    }
}
