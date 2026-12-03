<?php

namespace Tests\Feature\Result;

class AnalyticsTest extends ResultTestCase
{
    private function publishAll(): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $hod = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $hod->id]);
        $o = $this->base("/offerings/{$this->offering->id}");
        $this->actingAs($hod, 'api')->postJson("$o/submit")->assertOk();
        $this->actingAs($this->makeUser('admin'), 'api')->postJson("$o/approve")->assertOk();
    }

    public function test_dashboard_keeps_workflow_counters_but_pass_rate_is_published_only(): void
    {
        $this->publishAll();
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $url = $this->base('/dashboard?semesterId='.$this->semester->id);

        $d = $this->actingAs($admin, 'api')->getJson($url)->assertOk()->json('data');
        $this->assertSame([3, 0, 3], [$d['totalGrades'], $d['publishedCount'], $d['approvedCount']]);
        $this->assertEquals(0, $d['passRate']);                                            // nothing published yet: no pass rate

        $this->actingAs($this->makeUser('admin'), 'api')->postJson($this->base('/grades/publish/'.$this->semester->id));
        $d = $this->actingAs($admin, 'api')->getJson($url)->json('data');
        // B24.3 — c has no marks at all (total_score null), so publish now correctly never
        // includes them: 2 published (a, b), c stays APPROVED forever until they have marks.
        $this->assertSame([2, 1], [$d['publishedCount'], $d['approvedCount']]);
        $this->assertEquals(100, $d['passRate']);                                           // a: 79 (A); b, c: no grade_point -> not graded
    }

    public function test_distribution_grouped_and_performance_ignore_unpublished_grades(): void
    {
        $this->publishAll();
        $admin = $this->makeUser('admin');

        $this->actingAs($admin, 'api')->getJson($this->base('/grades/distribution?semesterId='.$this->semester->id))->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($admin, 'api')->getJson($this->base('/grades/grouped?groupBy=program&semesterId='.$this->semester->id))->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($admin, 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->assertOk()->assertExactJson(['data' => []]);

        $this->actingAs($admin, 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk();
        $dist = $this->actingAs($admin, 'api')->getJson($this->base('/grades/distribution?semesterId='.$this->semester->id))->json('data');
        $this->assertGreaterThanOrEqual(1, count($dist));
        $this->assertCount(1, $this->actingAs($admin, 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->json('data'));
    }

    public function test_analytics_are_scoped_and_permission_gated(): void
    {
        $this->publishAll();
        $this->actingAs($this->makeUser('admin'), 'api')->postJson($this->base('/grades/publish/'.$this->semester->id))->assertOk();
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);

        $this->actingAs($this->makeUser('admin', [], $other->id), 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($this->makeUser('admin', [], $this->mp->id), 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->assertOk()->assertJsonCount(1, 'data');

        // a HOD only sees their own departments' courses
        $hod = $this->makeUser('hod');
        $this->actingAs($hod, 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->assertOk()->assertExactJson(['data' => []]);
        $this->dept->update(['hod_user_id' => $hod->id]);
        $this->actingAs($hod, 'api')->getJson($this->base('/programs/performance?semesterId='.$this->semester->id))->assertOk()->assertJsonCount(1, 'data');

        // tutors and students have no analytics permission; the director does (read-only)
        $this->actingAs($this->makeUser('tutor'), 'api')->getJson($this->base('/dashboard'))->assertForbidden();
        $this->actingAs($this->makeUser('student'), 'api')->getJson($this->base('/grades/distribution'))->assertForbidden();
        $this->actingAs($this->makeUser('director'), 'api')->getJson($this->base('/reports/director-grade-summary'))->assertOk();
    }
}
