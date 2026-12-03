<?php

namespace Tests\Feature\StructureDeletion;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Smart delete for academic-structure records —
 * docs/structure-deletion/API_CONTRACT.md. Every test builds its own
 * uniquely-named fixture and runs inside a rolled-back transaction.
 */
class StructureSmartDeleteTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = substr(md5(uniqid('', true)), 0, 7);
        Http::fake(); // any HTTP call (e.g. to Moodle) would be recorded; asserted none below
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- fixture ---------------------------------------------------------

    private function user(string $role): User
    {
        $u = 'sd' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'T', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user->fresh();
    }

    private function unitType(string $code): int
    {
        $id = DB::table('academic_unit_types')->where('code', $code)->value('id');

        return $id !== null ? (int) $id : (int) DB::table('academic_unit_types')->insertGetId(['code' => $code, 'label' => ucfirst(strtolower($code))]);
    }

    private function unit(array $attrs): int
    {
        return (int) DB::table('academic_units')->insertGetId($attrs + ['type_id' => $this->unitType('SECTION'), 'name' => 'Unit ' . uniqid(), 'is_active' => true]);
    }

    private function buildFixture(): void
    {
        $u = $this->u;
        $id = &$this->ids;

        $id['mp'] = (int) DB::table('major_programs')->insertGetId(['code' => "MP$u", 'name' => "Major $u"]);
        $id['mp2'] = (int) DB::table('major_programs')->insertGetId(['code' => "MQ$u", 'name' => "Major Two $u"]);
        $id['facA'] = (int) DB::table('faculties')->insertGetId(['name' => "Faculty A $u", 'code' => "FA$u", 'major_program_id' => $id['mp']]);
        $id['facB'] = (int) DB::table('faculties')->insertGetId(['name' => "Faculty B $u", 'code' => "FB$u"]);
        $id['deptA'] = (int) DB::table('departments')->insertGetId(['faculty_id' => $id['facA'], 'name' => "Dept A $u", 'code' => "DA$u"]);
        $id['deptB'] = (int) DB::table('departments')->insertGetId(['faculty_id' => $id['facB'], 'name' => "Dept B $u", 'code' => "DB$u"]);
        $program = fn (string $c, int $dept) => (int) DB::table('programs')->insertGetId(['department_id' => $dept, 'major_program_id' => $id['mp'], 'name' => "Prog $c $u", 'code' => "P$c$u", 'degree_type' => 'BSc', 'duration_years' => 4, 'min_credit_units' => 120]);
        $id['progA'] = $program('A', $id['deptA']);
        $id['progB'] = $program('B', $id['deptB']);

        $n = random_int(70000, 79999);
        $id['levelA'] = (int) DB::table('levels')->insertGetId(['name' => "L$n$u", 'numeric_value' => $n]);
        $id['levelB'] = (int) DB::table('levels')->insertGetId(['name' => 'L' . ($n + 1) . $u, 'numeric_value' => $n + 1]);

        $cohort = fn (int $prog, string $code) => (int) DB::table('cohorts')->insertGetId(['program_id' => $prog, 'code' => $code, 'name' => "Cohort $code $u", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $id['cohortA'] = $cohort($id['progA'], "C1$u");
        $id['cohortA2'] = $cohort($id['progA'], "C2$u");

        // Mirror nodes: faculty > department > programme > a level node placed under the programme.
        $id['unitFacA'] = $this->unit(['type_id' => $this->unitType('FACULTY'), 'faculty_id' => $id['facA'], 'name' => "Faculty A $u"]);
        $id['unitFacB'] = $this->unit(['type_id' => $this->unitType('FACULTY'), 'faculty_id' => $id['facB'], 'name' => "Faculty B $u"]);
        $id['unitDeptA'] = $this->unit(['type_id' => $this->unitType('DEPARTMENT'), 'department_id' => $id['deptA'], 'parent_id' => $id['unitFacA'], 'name' => "Dept A $u"]);
        $id['unitDeptB'] = $this->unit(['type_id' => $this->unitType('DEPARTMENT'), 'department_id' => $id['deptB'], 'parent_id' => $id['unitFacB'], 'name' => "Dept B $u"]);
        $id['unitProgA'] = $this->unit(['type_id' => $this->unitType('PROGRAM'), 'program_id' => $id['progA'], 'parent_id' => $id['unitDeptA'], 'name' => "Prog A $u"]);
        $id['unitLevelUnderProgA'] = $this->unit(['type_id' => $this->unitType('LEVEL'), 'level_id' => $id['levelA'], 'parent_id' => $id['unitProgA'], 'name' => "L $u"]);

        // Standalone nodes: root > stream > section, with a custom type.
        $id['customType'] = (int) DB::table('academic_unit_types')->insertGetId(['code' => "T$u", 'label' => "Type $u"]);
        $id['root'] = $this->unit(['name' => "Root $u"]);
        $id['stream'] = $this->unit(['name' => "Stream $u", 'parent_id' => $id['root'], 'type_id' => $id['customType']]);
        $id['section'] = $this->unit(['name' => "Section $u", 'parent_id' => $id['stream']]);

        // LMS link rows (local only).
        $id['catProgA'] = random_int(800000, 849999);
        $id['catStream'] = random_int(850000, 899999);
        DB::table('moodle_sync_categories')->insert([
            ['academic_unit_id' => $id['unitProgA'], 'moodle_category_id' => $id['catProgA'], 'moodle_category_name' => "LMS Prog A $u", 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL'],
            ['academic_unit_id' => $id['stream'], 'moodle_category_id' => $id['catStream'], 'moodle_category_name' => "LMS Stream $u", 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL'],
        ]);

        // Two students on programme A, in cohort A, at level A.
        for ($i = 1; $i <= 2; $i++) {
            $user = User::query()->create(['email' => "st$i$u@test.local", 'username' => "st$i$u", 'first_name' => 'S', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
            $id["student$i"] = (int) DB::table('students')->insertGetId(['user_id' => $user->id, 'matric_number' => "M$i$u", 'program_id' => $id['progA'], 'current_level_id' => $id['levelA'], 'current_cohort_id' => $id['cohortA'], 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE']);
        }

        DB::table('legacy_id_map')->insert(['legacy_table' => 'program', 'legacy_id' => "x$u", 'entity' => 'program', 'new_table' => 'programs', 'new_id' => $id['progA']]);
    }

    // ---- helpers ---------------------------------------------------------

    private function impact(User $as, string $type, int $id): array
    {
        return $this->actingAs($as, 'api')->getJson("/api/v1/academic/structure/$type/$id/delete-impact")->assertOk()->json('data');
    }

    private function keys(array $impact, string $bucket): array
    {
        return array_column($impact[$bucket], 'count', 'key');
    }

    private function smartDelete(User $as, string $type, int $id, array $body)
    {
        return $this->actingAs($as, 'api')->postJson("/api/v1/academic/structure/$type/$id/delete", $body);
    }

    // ---- tests -----------------------------------------------------------

    public function test_non_super_admin_is_forbidden(): void
    {
        $admin = $this->user('admin');

        $this->actingAs($admin, 'api')->getJson("/api/v1/academic/structure/program/{$this->ids['progA']}/delete-impact")
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->smartDelete($admin, 'program', $this->ids['progA'], [])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertDatabaseHas('programs', ['id' => $this->ids['progA']]);
    }

    public function test_unknown_type_or_id_is_a_coded_404(): void
    {
        $sa = $this->user('super_admin');

        $this->actingAs($sa, 'api')->getJson('/api/v1/academic/structure/semester/1/delete-impact')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->actingAs($sa, 'api')->getJson('/api/v1/academic/structure/program/999999999/delete-impact')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_impact_lists_dependents_for_every_type(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;

        $expect = [
            ['major_program', $i['mp'], 'reassign', 'programs.major_program_id', 2],
            ['major_program', $i['mp'], 'reassign', 'faculties.major_program_id', 1],
            ['faculty', $i['facA'], 'reassign', 'departments.faculty_id', 1],
            ['faculty', $i['facA'], 'removed', 'academic_units.faculty_id', 1],
            ['department', $i['deptA'], 'reassign', 'programs.department_id', 1],
            ['program', $i['progA'], 'reassign', 'students.program_id', 2],
            ['program', $i['progA'], 'reassign', 'cohorts.program_id', 2],
            ['program', $i['progA'], 'removed', 'academic_units.program_id', 1],
            ['program', $i['progA'], 'removed', 'moodle_sync_categories.academic_unit_id', 1],
            ['program', $i['progA'], 'removed', 'legacy_id_map.new_id', 1],
            ['level', $i['levelA'], 'reassign', 'students.current_level_id', 2],
            ['level', $i['levelA'], 'removed', 'academic_units.level_id', 1],
            ['cohort', $i['cohortA'], 'reassign', 'students.current_cohort_id', 2],
            ['academic_unit', $i['stream'], 'reassign', 'academic_units.parent_id', 1],
            ['academic_unit', $i['stream'], 'removed', 'moodle_sync_categories.academic_unit_id', 1],
            ['academic_unit_type', $i['customType'], 'reassign', 'academic_units.type_id', 1],
        ];

        foreach ($expect as [$type, $id, $bucket, $key, $count]) {
            $impact = $this->impact($sa, $type, $id);
            $this->assertTrue($impact['canDelete'], "$type can be deleted");
            $this->assertNotEmpty($impact['impactId']);
            $this->assertSame($impact['subject']['name'], $impact['confirmationText']);
            $this->assertSame($count, $this->keys($impact, $bucket)[$key] ?? null, "$type: $bucket.$key");
        }

        $program = $this->impact($sa, 'program', $i['progA']);
        $students = collect($program['reassign'])->firstWhere('key', 'students.program_id');
        $this->assertTrue($students['required']);
        $this->assertSame('program', $students['targetType']);
        $optionIds = array_column($students['options'], 'id');
        $this->assertContains($i['progB'], $optionIds);
        $this->assertNotContains($i['progA'], $optionIds);
        $this->assertSame([['kind' => 'category', 'lmsId' => $i['catProgA'], 'name' => "LMS Prog A {$this->u}", 'detail' => 'Stays on the LMS; no longer linked to the portal.']], $program['lms']);

        // A cohort can only be reassigned within its own programme.
        $cohort = $this->impact($sa, 'cohort', $i['cohortA']);
        $this->assertSame([$i['cohortA2']], array_column(collect($cohort['reassign'])->firstWhere('key', 'students.current_cohort_id')['options'], 'id'));

        // A unit's own descendants are never offered as a new parent.
        $stream = $this->impact($sa, 'academic_unit', $i['stream']);
        $parentOptions = array_column(collect($stream['reassign'])->firstWhere('key', 'academic_units.parent_id')['options'], 'id');
        $this->assertNotContains($i['section'], $parentOptions);
        $this->assertNotContains($i['stream'], $parentOptions);
        $this->assertContains($i['root'], $parentOptions);
    }

    public function test_required_reassignment_is_enforced_and_targets_validated(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        $impact = $this->impact($sa, 'program', $i['progA']);
        $base = ['impactId' => $impact['impactId'], 'confirmation' => $impact['confirmationText']];

        $res = $this->smartDelete($sa, 'program', $i['progA'], $base)->assertStatus(422)->assertJsonPath('code', 'REASSIGNMENT_REQUIRED');
        $this->assertContains('students.program_id', $res->json('details.missing'));
        $this->assertContains('cohorts.program_id', $res->json('details.missing'));

        $this->smartDelete($sa, 'program', $i['progA'], $base + ['reassignments' => [['key' => 'students.program_id', 'targetId' => $i['progA']]]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_REASSIGNMENT')->assertJsonPath('details.key', 'students.program_id');
        $this->smartDelete($sa, 'program', $i['progA'], $base + ['reassignments' => [['key' => 'students.program_id', 'targetId' => 999999999]]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_REASSIGNMENT');
        $this->smartDelete($sa, 'program', $i['progA'], $base + ['reassignments' => [['key' => 'grades.course_id', 'targetId' => $i['progB']]]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_REASSIGNMENT');

        $this->assertDatabaseHas('programs', ['id' => $i['progA']]);
        $this->assertSame(2, DB::table('students')->where('program_id', $i['progA'])->count());
    }

    public function test_wrong_confirmation_is_refused(): void
    {
        $sa = $this->user('super_admin');
        $impact = $this->impact($sa, 'cohort', $this->ids['cohortA']);

        $this->smartDelete($sa, 'cohort', $this->ids['cohortA'], ['impactId' => $impact['impactId'], 'confirmation' => strtolower($impact['confirmationText'])])
            ->assertStatus(422)->assertJsonPath('code', 'CONFIRMATION_MISMATCH');
        $this->assertDatabaseHas('cohorts', ['id' => $this->ids['cohortA']]);
    }

    public function test_stale_expired_or_foreign_impact_is_refused(): void
    {
        $sa = $this->user('super_admin');
        $other = $this->user('super_admin');
        $i = $this->ids;
        $impact = $this->impact($sa, 'cohort', $i['cohortA']);
        $body = ['impactId' => $impact['impactId'], 'confirmation' => $impact['confirmationText']];

        // Another super admin cannot use this review.
        $this->smartDelete($other, 'cohort', $i['cohortA'], $body)->assertStatus(409)->assertJsonPath('code', 'IMPACT_EXPIRED');
        // Nor can it be used for another record.
        $this->smartDelete($sa, 'cohort', $i['cohortA2'], $body)->assertStatus(409)->assertJsonPath('code', 'IMPACT_EXPIRED');

        // A dependent changes after the review.
        DB::table('students')->where('id', $i['student2'])->update(['current_cohort_id' => null]);
        $this->smartDelete($sa, 'cohort', $i['cohortA'], $body)->assertStatus(409)->assertJsonPath('code', 'IMPACT_STALE')
            ->assertJsonPath('details.changed', ['students.current_cohort_id']);

        // Expired.
        $fresh = $this->impact($sa, 'cohort', $i['cohortA']);
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->smartDelete($sa, 'cohort', $i['cohortA'], ['impactId' => $fresh['impactId'], 'confirmation' => $fresh['confirmationText']])
            ->assertStatus(409)->assertJsonPath('code', 'IMPACT_EXPIRED');

        $this->assertDatabaseHas('cohorts', ['id' => $i['cohortA']]);
    }

    public function test_program_delete_moves_students_to_the_target_and_keeps_them(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        // Cohort codes are unique per programme only, so moving them to B is fine.
        $impact = $this->impact($sa, 'program', $i['progA']);

        $res = $this->smartDelete($sa, 'program', $i['progA'], [
            'impactId' => $impact['impactId'],
            'confirmation' => "  {$impact['confirmationText']} ",
            'reassignments' => [
                ['key' => 'students.program_id', 'targetId' => $i['progB']],
                ['key' => 'cohorts.program_id', 'targetId' => $i['progB']],
            ],
        ])->assertOk();

        $res->assertJsonPath('data.deleted.id', $i['progA'])->assertJsonPath('data.lmsUnlinked', 1);
        $reassigned = collect($res->json('data.reassigned'))->keyBy('key');
        $this->assertSame(2, $reassigned['students.program_id']['count']);
        $this->assertSame("Prog B {$this->u}", $reassigned['students.program_id']['targetName']);

        $this->assertDatabaseMissing('programs', ['id' => $i['progA']]);
        $this->assertSame(2, DB::table('students')->whereIn('id', [$i['student1'], $i['student2']])->where('program_id', $i['progB'])->count());
        $this->assertSame(2, DB::table('cohorts')->whereIn('id', [$i['cohortA'], $i['cohortA2']])->where('program_id', $i['progB'])->count());
        $this->assertSame(2, DB::table('students')->whereIn('id', [$i['student1'], $i['student2']])->where('current_cohort_id', $i['cohortA'])->count(), 'students keep their (moved) cohort');

        // Mirror node and its LMS link gone; the level node under it moved up, not cascaded.
        $this->assertDatabaseMissing('academic_units', ['id' => $i['unitProgA']]);
        $this->assertDatabaseMissing('moodle_sync_categories', ['moodle_category_id' => $i['catProgA']]);
        $this->assertDatabaseHas('academic_units', ['id' => $i['unitLevelUnderProgA'], 'parent_id' => $i['unitDeptA']]);
        $this->assertDatabaseMissing('legacy_id_map', ['new_table' => 'programs', 'new_id' => $i['progA']]);

        $audit = DB::table('audit_logs')->where('entity_type', 'Program')->where('entity_id', $i['progA'])->where('action', 'DELETE')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('STRUCTURE_SMART_DELETE', json_decode($audit->new_values, true)['source']);
        $this->assertSame(2, json_decode($audit->old_values, true)['groups']['reassign:students.program_id']['count']);

        Http::assertNothingSent();
    }

    public function test_reassignment_conflict_rolls_everything_back(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        // Programme B already has a cohort with programme A's first cohort code.
        DB::table('cohorts')->insert(['program_id' => $i['progB'], 'code' => "C1{$this->u}", 'name' => 'Clash', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $impact = $this->impact($sa, 'program', $i['progA']);

        $this->smartDelete($sa, 'program', $i['progA'], [
            'impactId' => $impact['impactId'],
            'confirmation' => $impact['confirmationText'],
            'reassignments' => [
                ['key' => 'students.program_id', 'targetId' => $i['progB']],
                ['key' => 'cohorts.program_id', 'targetId' => $i['progB']],
            ],
        ])->assertStatus(409)->assertJsonPath('code', 'REASSIGNMENT_CONFLICT')->assertJsonPath('details.key', 'cohorts.program_id');

        $this->assertDatabaseHas('programs', ['id' => $i['progA']]);
        $this->assertSame(2, DB::table('students')->where('program_id', $i['progA'])->count(), 'students moved before the conflict were rolled back');
    }

    public function test_faculty_delete_keeps_departments_unlinked_by_default(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        $impact = $this->impact($sa, 'faculty', $i['facA']);

        $this->smartDelete($sa, 'faculty', $i['facA'], ['impactId' => $impact['impactId'], 'confirmation' => $impact['confirmationText']])->assertOk();

        $this->assertDatabaseMissing('faculties', ['id' => $i['facA']]);
        $this->assertDatabaseHas('departments', ['id' => $i['deptA'], 'faculty_id' => null]);
        $this->assertDatabaseHas('programs', ['id' => $i['progA'], 'department_id' => $i['deptA']]);
        $this->assertDatabaseMissing('academic_units', ['id' => $i['unitFacA']]);
        $this->assertDatabaseHas('academic_units', ['id' => $i['unitDeptA'], 'parent_id' => null]);
        $this->assertDatabaseHas('academic_units', ['id' => $i['unitProgA'], 'parent_id' => $i['unitDeptA']]);
        $this->assertSame(2, DB::table('students')->where('program_id', $i['progA'])->count());
    }

    public function test_faculty_delete_can_move_departments_to_another_faculty(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        $impact = $this->impact($sa, 'faculty', $i['facA']);

        $this->smartDelete($sa, 'faculty', $i['facA'], [
            'impactId' => $impact['impactId'],
            'confirmation' => $impact['confirmationText'],
            'reassignments' => [['key' => 'departments.faculty_id', 'targetId' => $i['facB']]],
        ])->assertOk()->assertJsonPath('data.reassigned.0.targetId', $i['facB']);

        $this->assertDatabaseHas('departments', ['id' => $i['deptA'], 'faculty_id' => $i['facB']]);
        $this->assertDatabaseHas('academic_units', ['id' => $i['unitDeptA'], 'parent_id' => $i['unitFacB']]);
    }

    public function test_a_units_mirror_node_cannot_be_deleted_directly(): void
    {
        $sa = $this->user('super_admin');
        $impact = $this->impact($sa, 'academic_unit', $this->ids['unitFacA']);

        $this->assertFalse($impact['canDelete']);
        $this->assertStringContainsString('Delete the faculty instead', $impact['blockedReason']);

        $this->smartDelete($sa, 'academic_unit', $this->ids['unitFacA'], ['impactId' => $impact['impactId'], 'confirmation' => $impact['confirmationText']])
            ->assertStatus(409)->assertJsonPath('code', 'DELETE_BLOCKED');
        $this->assertDatabaseHas('academic_units', ['id' => $this->ids['unitFacA']]);
    }

    public function test_standalone_unit_delete_moves_children_up_and_drops_only_the_local_lms_link(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        $impact = $this->impact($sa, 'academic_unit', $i['stream']);
        $this->assertSame([['kind' => 'category', 'lmsId' => $i['catStream'], 'name' => "LMS Stream {$this->u}", 'detail' => 'Stays on the LMS; no longer linked to the portal.']], $impact['lms']);

        $this->smartDelete($sa, 'academic_unit', $i['stream'], ['impactId' => $impact['impactId'], 'confirmation' => $impact['confirmationText']])
            ->assertOk()->assertJsonPath('data.lmsUnlinked', 1);

        $this->assertDatabaseMissing('academic_units', ['id' => $i['stream']]);
        $this->assertDatabaseHas('academic_units', ['id' => $i['section'], 'parent_id' => $i['root']]);
        $this->assertDatabaseMissing('moodle_sync_categories', ['moodle_category_id' => $i['catStream']]);
        Http::assertNothingSent();
    }

    public function test_level_and_type_deletes_reassign_required_references(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;

        $level = $this->impact($sa, 'level', $i['levelA']);
        $this->smartDelete($sa, 'level', $i['levelA'], [
            'impactId' => $level['impactId'],
            'confirmation' => $level['confirmationText'],
            'reassignments' => [['key' => 'students.current_level_id', 'targetId' => $i['levelB']]],
        ])->assertOk();
        $this->assertDatabaseMissing('levels', ['id' => $i['levelA']]);
        $this->assertSame(2, DB::table('students')->where('current_level_id', $i['levelB'])->whereIn('id', [$i['student1'], $i['student2']])->count());
        $this->assertDatabaseMissing('academic_units', ['id' => $i['unitLevelUnderProgA']]);

        $type = $this->impact($sa, 'academic_unit_type', $i['customType']);
        $sectionType = $this->unitType('SECTION');
        $this->smartDelete($sa, 'academic_unit_type', $i['customType'], [
            'impactId' => $type['impactId'],
            'confirmation' => $type['confirmationText'],
            'reassignments' => [['key' => 'academic_units.type_id', 'targetId' => $sectionType]],
        ])->assertOk();
        $this->assertDatabaseHas('academic_units', ['id' => $i['stream'], 'type_id' => $sectionType]);

        // Built-in types are refused outright.
        $builtIn = $this->impact($sa, 'academic_unit_type', $this->unitType('FACULTY'));
        $this->assertFalse($builtIn['canDelete']);
    }

    public function test_major_program_delete_removes_its_admission_steps_without_asking_for_a_target(): void
    {
        $sa = $this->user('super_admin');
        $i = $this->ids;
        $u = $this->u;

        $step = fn (int $mp, string $key) => (int) DB::table('admission_step_definitions')->insertGetId(['group' => 'FORM', 'step_key' => "$key$u", 'step_order' => 1, 'label' => "Step $key", 'major_program_id' => $mp]);
        $stepA = $step($i['mp'], 'A');
        $stepB = $step($i['mp'], 'B');
        $otherStep = $step($i['mp2'], 'A');
        $field = (int) DB::table('admission_form_fields')->insertGetId(['admission_step_definition_id' => $stepA, 'key' => "f$u", 'label' => 'F', 'type' => 'TEXT', 'order' => 1]);

        // An applicant already progressed on one of them (session belongs to the other major programme).
        $session = (int) DB::table('academic_sessions')->insertGetId(['name' => "S$u", 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'major_program_id' => $i['mp2']]);
        $applicant = $this->user('super_admin');
        $progress = (int) DB::table('admission_stage_progress')->insertGetId(['user_id' => $applicant->id, 'session_id' => $session, 'step_id' => $stepA, 'stage_key' => "A$u", 'status' => 'COMPLETED']);

        $impact = $this->impact($sa, 'major_program', $i['mp']);
        $this->assertArrayNotHasKey('admission_step_definitions.major_program_id', $this->keys($impact, 'reassign'));
        $removed = $this->keys($impact, 'removed');
        $this->assertSame(2, $removed['admission_step_definitions.major_program_id']);
        $this->assertSame(1, $removed['admission_form_fields.admission_step_definition_id']);
        $this->assertSame(1, $removed['admission_stage_progress.step_id']);

        // No reassignment given for the steps: the delete still goes through.
        $this->smartDelete($sa, 'major_program', $i['mp'], [
            'impactId' => $impact['impactId'],
            'confirmation' => $impact['confirmationText'],
            'reassignments' => [],
        ])->assertOk();

        $this->assertDatabaseMissing('major_programs', ['id' => $i['mp']]);
        $this->assertSame(0, DB::table('admission_step_definitions')->whereIn('id', [$stepA, $stepB])->count());
        $this->assertDatabaseMissing('admission_form_fields', ['id' => $field]);
        $this->assertDatabaseMissing('admission_stage_progress', ['id' => $progress]);
        $this->assertDatabaseHas('admission_step_definitions', ['id' => $otherStep, 'major_program_id' => $i['mp2']]);
    }
}
