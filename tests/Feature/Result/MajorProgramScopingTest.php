<?php

namespace Tests\Feature\Result;

/** BACKEND_DEVIATIONS A36 — Moodle course/enrollment sync lists and admission cycles are major-program scoped. */
class MajorProgramScopingTest extends ResultTestCase
{
    public function test_moodle_course_sync_list_is_scoped_and_filterable(): void
    {
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $ids = fn ($user, $q = '') => collect($this->actingAs($user, 'api')->getJson('/api/v1/moodle-sync/courses'.$q)->assertOk()->json('data'))->pluck('id')->all();

        $mine = $this->makeUser('admin', [], $this->mp->id);
        $theirs = $this->makeUser('admin', [], $other->id);
        $this->assertContains($this->sync->id, $ids($mine));
        $this->assertNotContains($this->sync->id, $ids($theirs));

        $unscoped = $this->makeUser('super_admin');
        $this->assertContains($this->sync->id, $ids($unscoped));
        $this->assertNotContains($this->sync->id, $ids($unscoped, '?majorProgramId='.$other->id));
        $this->assertContains($this->sync->id, $ids($unscoped, '?majorProgramId='.$this->mp->id));
    }

    public function test_moodle_enrollment_sync_list_and_cycles_respond_scoped(): void
    {
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $theirs = $this->makeUser('admin', [], $other->id);

        $this->actingAs($theirs, 'api')->getJson('/api/v1/moodle-sync/enrollments')->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($theirs, 'api')->getJson('/api/v1/admissions/cycles?sessionId='.$this->session->id)->assertOk()->assertExactJson(['data' => []]);
        // an out-of-scope narrowing param is refused, as everywhere else in A4
        $this->actingAs($theirs, 'api')->getJson('/api/v1/moodle-sync/courses?majorProgramId='.$this->mp->id)->assertForbidden();
    }
}
