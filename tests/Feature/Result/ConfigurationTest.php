<?php

namespace Tests\Feature\Result;

use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;

class ConfigurationTest extends ResultTestCase
{
    private function schemePayload(array $over = []): array
    {
        return $over + ['name' => 'Cfg '.$this->uniq(), 'schemeType' => 'SIMPLE_AVERAGE', 'passMark' => 40, 'caWeightPercent' => 40, 'examWeightPercent' => 60, 'majorProgramId' => $this->mp->id];
    }

    public function test_scheme_crud_is_scoped_by_major_program(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);

        $created = $this->actingAs($admin, 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload())->assertCreated()->json('data');
        $this->assertFalse($created['isValid']);                                        // no scales yet
        $this->assertSame($this->mp->id, $created['majorProgramId']);

        // an admin can neither create in another program nor a null-owner template
        $this->actingAs($admin, 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload(['majorProgramId' => $other->id]))->assertNotFound();
        $this->actingAs($admin, 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload(['majorProgramId' => null]))->assertForbidden();
        $this->actingAs($this->makeUser('super_admin'), 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload(['majorProgramId' => null]))->assertCreated();

        // an admin scoped elsewhere cannot even see it
        $stranger = $this->makeUser('admin', [], $other->id);
        $this->actingAs($stranger, 'api')->getJson($this->base('/grading-schemes/'.$created['id']))->assertNotFound();
        $ids = collect($this->actingAs($stranger, 'api')->getJson($this->base('/grading-schemes'))->json('data'))->pluck('id');
        $this->assertNotContains($created['id'], $ids);

        $this->actingAs($admin, 'api')->patchJson($this->base('/grading-schemes/'.$created['id']), ['caWeightPercent' => 30, 'examWeightPercent' => 70])->assertOk()->assertJsonPath('data.caWeightPercent', 30);
        $this->actingAs($this->makeUser('tutor'), 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload())->assertForbidden();
        $this->actingAs($admin, 'api')->postJson($this->base('/grading-schemes'), ['name' => '', 'schemeType' => 'NOPE'])->assertStatus(422);
    }

    public function test_nested_scales_validate_overlap_and_contiguity(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $id = $this->actingAs($admin, 'api')->postJson($this->base('/grading-schemes'), $this->schemePayload(['caWeightPercent' => 30, 'examWeightPercent' => 70]))->json('data.id');
        $post = fn (array $b) => $this->actingAs($admin, 'api')->postJson($this->base("/grading-schemes/$id/grade-scales"), $b);

        $post(['grade' => 'F', 'minScore' => 0, 'maxScore' => 49.99, 'gradePoint' => 0])->assertCreated();
        $post(['grade' => 'X', 'minScore' => 40, 'maxScore' => 60])->assertStatus(422);                     // overlaps F
        $top = $post(['grade' => 'P', 'minScore' => 50, 'maxScore' => 100, 'gradePoint' => 4])->assertCreated()->json('data');

        $show = $this->actingAs($admin, 'api')->getJson($this->base("/grading-schemes/$id"))->json('data');
        $this->assertTrue($show['isValid']);                                                                // 49.99 -> 50.00 is contiguous
        $this->assertCount(2, $show['gradeScales']);

        $this->actingAs($admin, 'api')->patchJson($this->base("/grading-schemes/$id/grade-scales/{$top['id']}"), ['minScore' => 55])->assertOk();
        $this->assertFalse($this->actingAs($admin, 'api')->getJson($this->base("/grading-schemes/$id"))->json('data.isValid'));   // gap 49.99..55

        // weights that do not add to 100 are reported
        $this->actingAs($admin, 'api')->patchJson($this->base("/grading-schemes/$id"), ['examWeightPercent' => 50])->assertOk();
        $problems = $this->actingAs($admin, 'api')->getJson($this->base("/grading-schemes/$id"))->json('data.problems');
        $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, '100')));

        $this->actingAs($admin, 'api')->deleteJson($this->base("/grading-schemes/$id/grade-scales/{$top['id']}"))->assertNoContent();
        $this->actingAs($admin, 'api')->getJson($this->base("/grading-schemes/$id/grade-scales"))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_seeded_legacy_scheme_is_valid_with_point_zero_one_gaps(): void
    {
        $legacy = GradingScheme::query()->where('name', 'University 5-Point GPA')->first();
        $this->assertNotNull($legacy);
        $problems = app(\App\Modules\Result\Services\SchemeResolver::class)->validate($legacy);
        // v1.1: weights are only a fallback, so the seeded scheme (no weights, contiguous 0.01-gap scales) is valid
        $this->assertSame([], $problems);
    }

    public function test_delete_is_blocked_when_referenced(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $this->fakeMoodle($this->standardCells());
        $this->pull();                                                                     // grades now snapshot $this->scheme

        $mine = $this->makeScheme(30, 70, 'Mine '.$this->uniq(), $this->mp->id);
        $this->actingAs($admin, 'api')->deleteJson($this->base('/grading-schemes/'.$this->scheme->id))->assertForbidden();   // template-less? scheme is null-owner in fixture
        $this->scheme->update(['major_program_id' => $this->mp->id]);
        $this->actingAs($admin, 'api')->deleteJson($this->base('/grading-schemes/'.$this->scheme->id))->assertStatus(409)->assertJsonPath('code', 'SCHEME_IN_USE');
        $this->actingAs($admin, 'api')->deleteJson($this->base('/grading-schemes/'.$mine->id))->assertNoContent();
        $this->assertSame(0, GradeScale::query()->where('grading_scheme_id', $mine->id)->count());
    }

    public function test_program_override_resolution_and_validity_gate(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $mine = $this->makeScheme(40, 60, 'Override '.$this->uniq(), $this->mp->id);

        $r = $this->actingAs($admin, 'api')->getJson($this->base('/grading-schemes/resolve?programId='.$this->program->id))->assertOk()->json('data');
        $this->assertSame(['MAJOR_PROGRAM', $this->scheme->id], [$r['source'], $r['scheme']['id']]);

        $this->actingAs($admin, 'api')->patchJson($this->base("/programs/{$this->program->id}/grading-scheme"), ['gradingSchemeId' => $mine->id])
            ->assertOk()->assertJsonPath('data.source', 'PROGRAM');
        $r = $this->actingAs($admin, 'api')->getJson($this->base('/grading-schemes/resolve?programId='.$this->program->id))->json('data');
        $this->assertSame(['PROGRAM', $mine->id], [$r['source'], $r['scheme']['id']]);

        // inherit again
        $this->actingAs($admin, 'api')->patchJson($this->base("/programs/{$this->program->id}/grading-scheme"), ['gradingSchemeId' => null])->assertOk()->assertJsonPath('data.source', 'MAJOR_PROGRAM');

        // an invalid scheme (no scales) cannot be put to use
        $bad = GradingScheme::query()->create(['name' => 'Bad '.$this->uniq(), 'scheme_type' => 'SIMPLE_AVERAGE', 'ca_weight_percent' => 30, 'exam_weight_percent' => 70, 'is_active' => true, 'major_program_id' => $this->mp->id]);
        $this->actingAs($admin, 'api')->patchJson($this->base("/programs/{$this->program->id}/grading-scheme"), ['gradingSchemeId' => $bad->id])->assertStatus(422);

        // a program of another major program is a 404 for a scoped admin
        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $this->actingAs($this->makeUser('admin', [], $other->id), 'api')->patchJson($this->base("/programs/{$this->program->id}/grading-scheme"), ['gradingSchemeId' => null])->assertNotFound();

        // the override drives which weights a pull uses: 40/60 => a: (8+15)/30*40 = 30.67
        $this->actingAs($admin, 'api')->patchJson($this->base("/programs/{$this->program->id}/grading-scheme"), ['gradingSchemeId' => $mine->id])->assertOk();
        $this->fakeMoodle($this->standardCells());
        $this->pull();
        $this->assertSame([30.67, 56.0 * 60 / 70], [(float) $this->gradeOf('a')->raw_ca_score, (float) $this->gradeOf('a')->raw_exam_score]);
        $this->assertSame($mine->id, $this->gradeOf('a')->grading_scheme_id);
    }

    public function test_policy_get_put_validation_and_scope(): void
    {
        $admin = $this->makeUser('admin', [], $this->mp->id);
        $url = $this->base('/policies/'.$this->mp->id);

        $this->actingAs($admin, 'api')->getJson($url)->assertOk()->assertJsonPath('data.majorProgramId', $this->mp->id);
        $body = ['defaultGradingSchemeId' => $this->scheme->id, 'feeGateEnabled' => true, 'adjustmentApprovalThreshold' => 7.5, 'totalRounding' => 'HALF_UP_INTEGER', 'autoPullEnabled' => true];
        $this->actingAs($admin, 'api')->putJson($url, $body)->assertOk()->assertJsonPath('data.totalRounding', 'HALF_UP_INTEGER')->assertJsonPath('data.adjustmentApprovalThreshold', 7.5);
        $this->assertTrue(ResultPolicy::forMajorProgram($this->mp->id)->auto_pull_enabled);

        $this->actingAs($admin, 'api')->putJson($url, ['totalRounding' => 'BAD'] + $body)->assertStatus(422);
        $this->actingAs($admin, 'api')->putJson($url, ['defaultGradingSchemeId' => $this->makeScheme(30, 60, 'Broken '.$this->uniq())->id] + $body)->assertStatus(422);   // weights 90

        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
        $this->actingAs($admin, 'api')->getJson($this->base('/policies/'.$other->id))->assertNotFound();
        $this->actingAs($admin, 'api')->putJson($this->base('/policies/'.$other->id), $body)->assertNotFound();
        $this->actingAs($this->makeUser('hod'), 'api')->putJson($url, $body)->assertForbidden();
    }

    public function test_rounding_policy_is_applied_on_pull(): void
    {
        ResultPolicy::forMajorProgram($this->mp->id)->update(['total_rounding' => 'HALF_UP_INTEGER']);
        $this->fakeMoodle(['a' => [101 => 8, 102 => 15, 103 => 45.4 * 70 / 70 * 1], 'b' => [], 'c' => []]);
        $this->pull();
        // CA 23 + exam 45.4 = 68.4 -> 68
        $this->assertSame(68.0, (float) $this->gradeOf('a')->total_score);
    }
}
