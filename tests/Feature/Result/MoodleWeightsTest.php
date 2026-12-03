<?php

namespace Tests\Feature\Result;

use App\Models\Result\ResultPolicy;

/** Contract v1.1 (A46) and the frontend's change requests (A45 CR1/CR2, B13). */
class MoodleWeightsTest extends ResultTestCase
{
    private function o(string $suffix = ''): string
    {
        return $this->base("/offerings/{$this->offering->id}{$suffix}");
    }

    public function test_moodle_item_weights_override_the_scheme_weights(): void
    {
        // Moodle weights: CA1 .1, CA2 .3 (CA = 40 %), EXAM .6 (60 %) — the scheme says 30/70.
        $this->fakeMoodle($this->standardCells(), false, [101 => 0.1, 102 => 0.3, 103 => 0.6]);
        $this->pull();

        $sheet = $this->actingAs($this->makeUser('admin'), 'api')->getJson($this->o('/sheet'))->assertOk()->json('data');
        $this->assertEquals([40, 60, 'MOODLE'], [$sheet['summary']['caWeight'], $sheet['summary']['examWeight'], $sheet['summary']['weightSource']]);

        $a = collect($sheet['rows'])->firstWhere('studentId', $this->students['a']->id);
        // a: CA (8+15)/30*40 = 30.67, exam 56/70*60 = 48
        $this->assertEquals([30.67, 48, 78.67, 40, 60], [$a['rawCa'], $a['rawExam'], $a['total'], $a['caMax'], $a['examMax']]);
    }

    public function test_nested_category_weights_multiply(): void
    {
        $this->fakeMoodle($this->standardCells(), false, [101 => 0.5, 102 => 0.5, 103 => 1.0]);
        // put both CA items in a category worth 30 % of the course, exam item direct in the course (70 %)
        $this->app->instance(\App\Modules\Result\Services\MoodleGradebookReader::class, new class($this->app->make(\App\Modules\Result\Services\MoodleGradebookReader::class)) extends \App\Modules\Result\Services\MoodleGradebookReader {
            public function __construct(private $inner) {}
            public function items(int $c): array
            {
                return array_map(function ($i) {
                    if (in_array($i['id'], [101, 102], true)) { $i['categoryId'] = 7; }
                    if ($i['id'] === 103) { $i['weight'] = 0.7; }
                    return $i;
                }, $this->inner->items($c));
            }
            public function categories(int $c): array
            {
                return [1 => ['parent' => null, 'idnumber' => null, 'weight' => null], 7 => ['parent' => 1, 'idnumber' => 'CA', 'weight' => 0.3]];
            }
            public function grades(array $ids): array { return $this->inner->grades($ids); }
        });
        $this->pull();

        // CA items: .5 * .3 + .5 * .3 = .3 ; exam .7  => 30 / 70
        $sheet = $this->actingAs($this->makeUser('admin'), 'api')->getJson($this->o('/sheet'))->json('data.summary');
        $this->assertEquals([30, 70, 'MOODLE'], [$sheet['caWeight'], $sheet['examWeight'], $sheet['weightSource']]);
    }

    public function test_scheme_weights_are_the_fallback_and_missing_everywhere_blocks_the_sheet(): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $admin = $this->makeUser('admin');
        $s = $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data.summary');
        $this->assertEquals([30, 70, 'SCHEME'], [$s['caWeight'], $s['examWeight'], $s['weightSource']]);

        // scheme without weights and Moodle without weights -> WEIGHTS_UNRESOLVED, no scores, submit blocked
        $this->scheme->update(['ca_weight_percent' => null, 'exam_weight_percent' => null]);
        $this->pull();
        $sheet = $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data');
        $this->assertSame('NONE', $sheet['summary']['weightSource']);
        $a = collect($sheet['rows'])->firstWhere('studentId', $this->students['a']->id);
        $this->assertContains('WEIGHTS_UNRESOLVED', $a['flags']);
        $this->assertNull($a['total']);

        $this->actingAs($admin, 'api')->postJson($this->o('/submit'))->assertStatus(409)->assertJsonPath('code', 'WEIGHTS_UNRESOLVED');

        // Moodle weights appear -> the same scheme (no weights) now works
        $this->fakeMoodle($this->standardCells(), false, [101 => 0.1, 102 => 0.2, 103 => 0.7]);
        $this->pull();
        $a = collect($this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data.rows'))->firstWhere('studentId', $this->students['a']->id);
        $this->assertNotContains('WEIGHTS_UNRESOLVED', $a['flags']);
        $this->assertEquals(79, $a['total']);
    }

    public function test_scheme_weights_may_be_empty_but_not_half_set(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $scheme = $this->makeScheme(30, 70, 'Fallback '.$this->uniq(), $this->mp->id);
        $this->actingAs($admin, 'api')->patchJson($this->base('/grading-schemes/'.$scheme->id), ['caWeightPercent' => null, 'examWeightPercent' => null])->assertOk()->assertJsonPath('data.isValid', true);
        $this->actingAs($admin, 'api')->patchJson($this->base('/grading-schemes/'.$scheme->id), ['caWeightPercent' => 40])->assertOk()->assertJsonPath('data.isValid', false);
    }

    public function test_summary_exposes_submitter_last_pull_job_and_batch_creator(): void
    {
        $this->fakeMoodle($this->standardCells());
        $admin = $this->makeUser('admin');
        $job = $this->actingAs($admin, 'api')->postJson($this->base('/moodle/pull'), ['semesterId' => $this->semester->id])->assertStatus(202)->json('data.jobId');

        $summary = $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data.summary');
        $this->assertSame($job, $summary['lastPullJobId']);
        $this->assertNull($summary['submittedBy']);

        $hod = $this->makeUser('hod');
        $this->dept->update(['hod_user_id' => $hod->id]);
        $this->actingAs($hod, 'api')->postJson($this->o('/submit'))->assertOk();
        $summary = $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data.summary');
        $this->assertSame($hod->id, $summary['submittedBy']['id']);
        $this->assertNotEmpty($summary['submittedBy']['name']);
        $this->assertNotNull($summary['submittedAt']);

        $this->actingAs($admin, 'api')->postJson($this->o('/reject'), ['remarks' => 'again'])->assertOk();
        $batch = $this->actingAs($admin, 'api')->postJson($this->o('/adjustments'), ['type' => 'ADD_MARKS', 'component' => 'CA', 'value' => 1, 'target' => 'ALL', 'reason' => 'Small normalisation nudge'])->assertCreated()->json('data');
        $this->assertSame($admin->id, $batch['createdById']);
    }

    public function test_pull_jobs_status_accepts_a_comma_separated_list(): void
    {
        $admin = $this->makeUser('admin');
        $gj = \App\Models\Result\GradePullJob::query()->create(['semester_id' => $this->semester->id, 'requested_by' => $admin->id, 'status' => 'RUNNING', 'offerings_total' => 1]);
        \App\Models\Result\GradePullJob::query()->create(['semester_id' => $this->semester->id, 'requested_by' => $admin->id, 'status' => 'COMPLETED', 'offerings_total' => 1]);

        $ids = collect($this->actingAs($admin, 'api')->getJson($this->base('/moodle/pull-jobs?status=QUEUED,RUNNING&semesterId='.$this->semester->id))->json('data'))->pluck('id');
        $this->assertSame([$gj->id], $ids->all());
    }

    public function test_publish_preview_gate_agrees_with_the_policy_even_with_nothing_approved(): void
    {
        ResultPolicy::forMajorProgram($this->mp->id)->update(['fee_gate_enabled' => true]);
        $p = $this->actingAs($this->makeUser('admin'), 'api')->getJson($this->base('/publish/preview?semesterId='.$this->semester->id))->json('data');
        $this->assertTrue($p['feeGateEnabled']);
        $this->assertTrue($this->actingAs($this->makeUser('admin'), 'api')->getJson($this->base('/policies/'.$this->mp->id))->json('data.feeGateEnabled'));
    }

    public function test_legacy_grade_scales_list_only_the_default_scheme_and_null_points(): void
    {
        $this->makeScheme(30, 70, 'Other '.$this->uniq());
        \App\Models\Result\GradeScale::query()->create(['grading_scheme_id' => null, 'grade' => 'Z', 'min_score' => 200, 'max_score' => 201, 'grade_point' => null]);
        $rows = $this->actingAs($this->makeUser('admin'), 'api')->getJson($this->base('/grade-scales'))->assertOk()->json('data');

        $this->assertNotEmpty($rows);
        $z = collect($rows)->firstWhere('grade', 'Z');
        $this->assertNull($z['gradePoint']);
        $this->assertNull(collect($rows)->firstWhere('grade', 'A1'));    // WAEC band from another scheme is not listed
    }

    public function test_tutor_and_hod_no_longer_hold_gradebook_manage(): void
    {
        foreach (['tutor', 'hod'] as $role) {
            $this->assertFalse(\App\Models\Auth\Role::query()->where('name', $role)->first()->permissions()->where('name', 'gradebook.manage')->exists(), "$role must not hold gradebook.manage");
        }
    }

    public function test_a_never_pulled_sheet_reports_the_scheme_fallback_not_none(): void
    {
        $admin = $this->makeUser('admin');
        $s = $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->assertOk()->json('data.summary');
        $this->assertEquals([30, 70, 'SCHEME'], [$s['caWeight'], $s['examWeight'], $s['weightSource']]);
        $this->assertNull($s['lastPulledAt']);

        $this->scheme->update(['ca_weight_percent' => null, 'exam_weight_percent' => null]);
        $this->assertSame('NONE', $this->actingAs($admin, 'api')->getJson($this->o('/sheet'))->json('data.summary.weightSource'));   // NONE = nothing supplies weights
    }

    /** B13.1 — even a tutor holding EVERY results permission cannot write, on any route. */
    public function test_a_tutor_is_refused_on_every_score_writing_route_even_with_all_permissions(): void
    {
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $tutor = $this->makeUser('tutor');
        $lecturer = \App\Models\User\Lecturer::query()->create(['user_id' => $tutor->id, 'staff_number' => 'S'.$this->uniq(), 'designation' => 'Lecturer']);
        \App\Models\Course\CourseOfferingLecturer::query()->create(['offering_id' => $this->offering->id, 'lecturer_id' => $lecturer->id, 'role' => 'primary']);
        $role = \App\Models\Auth\Role::query()->where('name', 'tutor')->first();
        $role->permissions()->syncWithoutDetaching(\App\Models\Auth\Permission::query()->where('name', 'like', 'results.%')->orWhere('name', 'like', 'gradebook.%')->pluck('id')->all());

        $gid = $this->gradeOf('a')->id;
        $o = $this->o();
        $t = $this->actingAs($tutor->fresh(), 'api');
        $body = ['type' => 'ADD_MARKS', 'component' => 'CA', 'value' => 5, 'target' => 'ALL', 'reason' => 'Trying to add marks as a tutor'];
        $single = ['component' => 'CA', 'mode' => 'ADD', 'value' => 2, 'reason' => 'Trying to add marks as a tutor'];

        foreach ([
            ['postJson', $this->base('/moodle/pull'), ['semesterId' => $this->semester->id]],
            ['patchJson', "$o/grade-items/101", ['component' => 'EXCLUDED']],
            ['postJson', "$o/submit", []], ['postJson', "$o/approve", []], ['postJson', "$o/reject", ['remarks' => 'x']], ['postJson', "$o/reopen", ['reason' => 'because']],
            ['postJson', "$o/adjustments/preview", $body], ['postJson', "$o/adjustments", $body],
            ['postJson', $this->base('/adjustments/1/approve'), []], ['postJson', $this->base('/adjustments/1/reject'), ['note' => 'x']], ['postJson', $this->base('/adjustments/1/revert'), ['reason' => 'because']],
            ['patchJson', $this->base("/grades/$gid/adjust"), $single], ['postJson', $this->base("/grades/$gid/amend"), $single],
            ['postJson', $this->base('/grades/publish/'.$this->semester->id), []],
            ['postJson', $this->base('/grades'), ['studentId' => $this->students['a']->id, 'courseId' => $this->course->id, 'semesterId' => $this->semester->id, 'caScore' => 1, 'examScore' => 1]],
            ['postJson', $this->base('/grades/bulk'), ['courseId' => $this->course->id, 'semesterId' => $this->semester->id, 'grades' => [['studentId' => $this->students['a']->id, 'caScore' => 1, 'examScore' => 1]]]],
            ['patchJson', $this->base("/grades/$gid"), ['caScore' => 30]], ['patchJson', $this->base("/grades/$gid/submit"), []],
            ['patchJson', $this->base("/grades/$gid/approve"), []], ['patchJson', $this->base("/grades/$gid/reject"), []],
            ['putJson', $this->base('/policies/'.$this->mp->id), ['feeGateEnabled' => false, 'totalRounding' => 'NONE', 'autoPullEnabled' => false]],
            ['patchJson', $this->base('/grading-schemes/'.$this->scheme->id), ['name' => 'Hacked']],
        ] as [$method, $url, $payload]) {
            $res = $t->$method($url, $payload);
            $this->assertSame(403, $res->getStatusCode(), "$method $url answered ".$res->getStatusCode().' '.$res->getContent());
        }
        $this->assertSame(23.0, (float) $this->gradeOf('a')->ca_score);
    }
}
