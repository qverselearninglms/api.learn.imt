<?php

namespace Tests\Feature\Result;

class MoodlePullTest extends ResultTestCase
{
    public function test_pull_classifies_items_and_creates_a_row_for_every_enrolled_student(): void
    {
        $this->fakeMoodle($this->standardCells(), withUnmapped: true);
        $stats = $this->pull();

        $this->assertSame(3, $stats['created']);
        $this->assertDatabaseCount('moodle_grade_item_mappings', 4 + \App\Models\MoodleSync\MoodleGradeItemMapping::query()->where('moodle_sync_course_id', '!=', $this->sync->id)->count());

        $map = \App\Models\MoodleSync\MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $this->sync->id)->pluck('component', 'moodle_grade_item_id')->all();
        $this->assertSame(['CA', 'CA', 'EXAM', 'UNMAPPED'], array_values($map));

        // a: full — CA (8+15)/30*30 = 23, exam 56/70*70 = 56, total 79 -> A (70-100)
        $a = $this->gradeOf('a');
        $this->assertSame('MOODLE', $a->source);
        $this->assertEquals([23.0, 56.0, 79.0, 'DRAFT'], [(float) $a->raw_ca_score, (float) $a->raw_exam_score, (float) $a->total_score, $a->status]);
        $this->assertNull($a->flags);

        // b: CA2 missing -> CA 10/30*30 = 10 and MISSING_CA
        $b = $this->gradeOf('b');
        $this->assertSame(10.0, (float) $b->raw_ca_score);
        $this->assertSame(['MISSING_CA'], $b->flags);

        // c: nothing graded -> raws null, both components flagged, total null
        $c = $this->gradeOf('c');
        $this->assertNull($c->raw_ca_score);
        $this->assertNull($c->total_score);
        $this->assertEqualsCanonicalizing(['MISSING_CA', 'MISSING_EXAM'], $c->flags);

        $sheet = \App\Models\Result\ResultSheet::query()->where('course_offering_id', $this->offering->id)->first();
        $this->assertSame(1, (int) $sheet->unmapped_item_count);
        $this->assertNotNull($sheet->last_pulled_at);
    }

    public function test_repull_is_idempotent_and_never_overwrites_a_manual_mapping(): void
    {
        $this->fakeMoodle($this->standardCells(), withUnmapped: true);
        $this->pull();

        \App\Models\MoodleSync\MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $this->sync->id)->where('moodle_grade_item_id', 104)
            ->update(['component' => 'EXCLUDED', 'source' => 'MANUAL']);

        $stats = $this->pull();
        $this->assertSame(0, $stats['created']);
        $this->assertSame(3, $stats['updated']);
        $misc = \App\Models\MoodleSync\MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $this->sync->id)->where('moodle_grade_item_id', 104)->first();
        $this->assertSame(['EXCLUDED', 'MANUAL'], [$misc->component, $misc->source]);
        $this->assertSame(0, (int) \App\Models\Result\ResultSheet::query()->where('course_offering_id', $this->offering->id)->value('unmapped_item_count'));
    }

    public function test_row_past_draft_keeps_raw_and_gets_moodle_drift(): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $a = $this->gradeOf('a');
        $a->update(['status' => 'SUBMITTED']);
        \App\Models\Result\ResultSheet::query()->where('course_offering_id', $this->offering->id)->update(['status' => 'SUBMITTED']);

        // the tutor changes Quiz 1 from 8 to 10 in Moodle
        $cells = $this->standardCells();
        $cells['a'][101] = 10;
        $this->fakeMoodle($cells);
        $stats = $this->pull();

        $a = $this->gradeOf('a');
        $this->assertSame(1, $stats['drift']);
        $this->assertSame(23.0, (float) $a->raw_ca_score);                  // frozen
        $this->assertContains('MOODLE_DRIFT', $a->flags);
        $this->assertSame(25.0, (float) $a->moodle_drift['rawCa']);         // (10+15)/30*30
    }

    public function test_draft_repull_supersedes_a_set_adjustment_once_moodle_has_a_real_grade(): void
    {
        // b is missing CA2, exam present. Fill exam-less c via a SET adjustment, then Moodle grades it.
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $c = $this->gradeOf('c');
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'api')->postJson($this->base("/offerings/{$this->offering->id}/adjustments"), [
            'type' => 'SET_MISSING', 'component' => 'EXAM', 'value' => 30, 'target' => 'MISSING_ONLY', 'reason' => 'Awaiting sitting, provisional',
        ])->assertCreated();
        $this->assertSame(30.0, (float) $c->fresh()->exam_score);

        $cells = $this->standardCells();
        $cells['c'] = [103 => 35];
        $this->fakeMoodle($cells);
        $this->pull();

        $c = $c->fresh();
        $this->assertSame(35.0, (float) $c->exam_score);                     // real Moodle grade wins
        $this->assertContains('ADJUSTMENT_SUPERSEDED', $c->flags);
        $this->assertSame('SUPERSEDED', \App\Models\Result\GradeAdjustment::query()->where('grade_id', $c->id)->value('status'));
    }

    public function test_no_scheme_resolved_flags_rows_and_blocks_scores(): void
    {
        \App\Models\Result\ResultPolicy::forMajorProgram($this->mp->id)->update(['default_grading_scheme_id' => null]);
        $this->fakeMoodle($this->standardCells());
        $this->pull();

        $a = $this->gradeOf('a');
        $this->assertContains('SCHEME_UNRESOLVED', $a->flags);
        $this->assertNull($a->total_score);
        $this->assertNull($a->grading_scheme_id);
    }

    public function test_pull_endpoint_queues_a_job_and_reports_progress(): void
    {
        $this->fakeMoodle($this->standardCells());
        $admin = $this->makeUser('admin');

        $res = $this->actingAs($admin, 'api')->postJson($this->base('/moodle/pull'), ['semesterId' => $this->semester->id])->assertStatus(202);
        $jobId = $res->json('data.jobId');
        $this->assertSame(1, $res->json('data.offeringsQueued'));

        $job = $this->actingAs($admin, 'api')->getJson($this->base("/moodle/pull-jobs/$jobId"))->assertOk()->json('data');
        $this->assertSame('COMPLETED', $job['status']);
        $this->assertSame([1, 1, 3, []], [$job['offeringsTotal'], $job['offeringsDone'], $job['rowsCreated'], $job['errors']]);
        $this->actingAs($admin, 'api')->getJson($this->base('/moodle/pull-jobs?semesterId='.$this->semester->id))->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_pull_needs_results_sync_permission(): void
    {
        $tutor = $this->makeUser('tutor');
        $this->actingAs($tutor, 'api')->postJson($this->base('/moodle/pull'), ['semesterId' => $this->semester->id])->assertForbidden();
        $this->actingAs($this->makeUser('admin'), 'api')->postJson($this->base('/moodle/pull'), [])->assertStatus(422)->assertJsonValidationErrors('semesterId');
    }

    public function test_pull_never_touches_a_legacy_manual_grade(): void
    {
        $g = \App\Models\Result\Grade::query()->create(['student_id' => $this->students['a']->id, 'course_id' => $this->course->id, 'semester_id' => $this->semester->id, 'ca_score' => 11, 'exam_score' => 22, 'total_score' => 33, 'status' => 'DRAFT', 'source' => 'MANUAL']);
        $this->fakeMoodle($this->standardCells());
        $stats = $this->pull();

        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(33.0, (float) $g->fresh()->total_score);
    }
}
