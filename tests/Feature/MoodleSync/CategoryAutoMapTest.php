<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Configuration\FeatureFlag;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Support\StructureProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Category auto-map (2026-10-09): a polytechnic Moodle tree
 * (School → Department → ND → ND I → 1st/2nd Semester, plus a hidden
 * General Studies Division) is classified by the structure profile and
 * mapped in one reviewed apply.
 */
class CategoryAutoMapTest extends TestCase
{
    use DatabaseTransactions;

    private int $base;
    private string $tag;
    /** @var list<array<string, mixed>> what the mocked Moodle returns — tests mutate it */
    private array $tree = [];
    /** @var list<array<string, mixed>> every updateCategories() payload */
    private array $idnumberWrites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = random_int(800000, 899999) * 10;
        $this->tag = substr(md5(uniqid('', true)), 0, 5);

        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('getCategories')->andReturnUsing(fn () => $this->tree);
            $m->shouldReceive('updateCategories')->andReturnUsing(function (array $payload) {
                $this->idnumberWrites[] = $payload;

                return [];
            });
        });
    }

    private function cat(int $offset, string $name, ?int $parentOffset, string $path, int $visible = 1): array
    {
        return ['id' => $this->base + $offset, 'name' => $name, 'idnumber' => '', 'parent' => $parentOffset === null ? 0 : $this->base + $parentOffset, 'path' => $path, 'visible' => $visible, 'sortorder' => $offset];
    }

    /** Root(0) → School(1) → Dept(2) → ND(3) → ND I(4) → 1st(5) / 2nd(6) Semester; ND I → "Misc" is at the semester depth. Hidden GS Division(7). */
    private function polytechnicTree(): array
    {
        $p = fn (int ...$offsets) => '/' . implode('/', array_map(fn ($o) => $this->base + $o, $offsets));

        return [
            $this->cat(0, "ODFL {$this->tag}", null, $p(0)),
            $this->cat(1, "School of Technology {$this->tag}", 0, $p(0, 1)),
            $this->cat(2, "Dept of Computer Sciences {$this->tag}", 1, $p(0, 1, 2)),
            $this->cat(3, 'ND', 2, $p(0, 1, 2, 3)),
            $this->cat(4, 'ND I', 3, $p(0, 1, 2, 3, 4)),
            $this->cat(5, '1st Semester', 4, $p(0, 1, 2, 3, 4, 5)),
            $this->cat(6, 'Second Semester', 4, $p(0, 1, 2, 3, 4, 6)),
            $this->cat(8, 'Misc', 4, $p(0, 1, 2, 3, 4, 8)),
            $this->cat(7, "00 General Studies Division {$this->tag}", 0, $p(0, 7), visible: 0),
        ];
    }

    private function admin(): User
    {
        $u = 'am' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Auto', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    /** Pulls the tree (creating placeholders) and resolves the root onto a polytechnic major program. */
    private function readyMajorProgram(User $admin): MajorProgram
    {
        FeatureFlag::query()->updateOrCreate(['feature' => 'moodle_category_automap'], ['enabled' => true]);
        $mp = MajorProgram::query()->create(['code' => 'POLY' . $this->tag, 'name' => "Poly {$this->tag}", 'is_active' => true]);

        $this->tree = $this->polytechnicTree();
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/pull')->assertCreated();

        $rootMapping = MoodleSyncCategory::query()->where('moodle_category_id', $this->base)->firstOrFail();
        $this->actingAs($admin, 'api')->postJson("/api/v1/moodle-sync/categories/{$rootMapping->id}/resolve", ['linkedEntity' => ['type' => 'major_program', 'id' => $mp->id]])->assertOk();

        $this->actingAs($admin, 'api')->patchJson("/api/v1/academic/major-programs/{$mp->id}", ['structureProfilePreset' => 'POLYTECHNIC', 'moodleRootCategoryId' => $this->base])
            ->assertOk()->assertJsonPath('data.structureProfile.levels.2.typeCode', 'PROGRAM');

        return $mp->fresh();
    }

    public function test_preview_classifies_the_polytechnic_tree_and_apply_builds_it(): void
    {
        $admin = $this->admin();
        $mp = $this->readyMajorProgram($admin);

        $preview = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->assertOk()->json('data');
        $nodes = collect($preview['nodes'])->keyBy(fn ($n) => $n['moodleId'] - $this->base);

        $this->assertSame(['FACULTY', 'DEPARTMENT', 'PROGRAM', 'LEVEL', 'SEMESTER', 'SEMESTER', 'FACULTY'], [$nodes[1]['typeCode'], $nodes[2]['typeCode'], $nodes[3]['typeCode'], $nodes[4]['typeCode'], $nodes[5]['typeCode'], $nodes[6]['typeCode'], $nodes[7]['typeCode']]);
        $this->assertTrue($nodes[7]['hidden'], 'The hidden General Studies Division is included, and flagged hidden.');
        $this->assertTrue($nodes[7]['willApply']);
        $this->assertSame(80, $nodes[3]['confidence'], 'ND matches its pattern (95) but is capped by its parent department (80).');
        $this->assertSame(1, $nodes[5]['termNumber']);
        $this->assertSame(2, $nodes[6]['termNumber']);
        $this->assertSame(Level::query()->where('name', 'ND I')->value('id'), $nodes[4]['levelId']);
        $this->assertFalse($nodes[8]['willApply'], "'Misc' at the semester depth has no term number, so it needs review.");
        $this->assertSame("ND Computer Sciences {$this->tag}", $nodes[3]['entity']['name']);
        $this->assertStringStartsWith('ND-', $nodes[3]['entity']['code']);
        $this->assertSame('SEMESTER', MoodleSyncCategory::query()->where('moodle_category_id', $this->base + 5)->value('suggested_type_code'), 'Suggestions are stored on the mapping row.');

        $result = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/apply', ['previewId' => $preview['previewId']])->assertOk()->json('data');

        $this->assertSame(7, $result['summary']['applied']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(0, $result['summary']['failed']);

        $faculty = Faculty::query()->where('name', "School of Technology {$this->tag}")->firstOrFail();
        $this->assertSame($mp->id, (int) $faculty->major_program_id);
        $department = Department::query()->where('name', "Dept of Computer Sciences {$this->tag}")->firstOrFail();
        $this->assertSame($faculty->id, (int) $department->faculty_id);
        $program = Program::query()->where('name', "ND Computer Sciences {$this->tag}")->firstOrFail();
        $this->assertSame('NATIONAL_DIPLOMA', $program->program_category);
        $this->assertSame('ND', $program->degree_type);
        $this->assertSame($department->id, (int) $program->department_id);
        $this->assertNotNull(Faculty::query()->where('name', "General Studies Division {$this->tag}")->first(), 'Leading "00 " is dropped from the entity name.');

        $unit = fn (int $offset) => MoodleSyncCategory::query()->where('moodle_category_id', $this->base + $offset)->firstOrFail()->academicUnit;
        $this->assertSame($program->id, (int) $unit(3)->program_id);
        $this->assertSame((int) $unit(3)->id, (int) $unit(4)->parent_id, 'ND I sits under ND.');
        $this->assertSame(1, $unit(5)->term_number);
        $this->assertSame(2, $unit(6)->term_number);
        $this->assertNull($unit(5)->semester_id, 'A term category never links to a dated semester.');
        $this->assertTrue(MoodleSyncCategory::query()->where('moodle_category_id', $this->base + 8)->value('needs_mapping'), "'Misc' stays unmapped.");

        $written = collect($this->idnumberWrites)->flatten(1)->pluck('idnumber', 'id');
        $this->assertSame('unit:' . $unit(5)->id, $written[$this->base + 5]);
    }

    public function test_an_override_applies_a_low_confidence_category_and_skip_leaves_one_out(): void
    {
        $admin = $this->admin();
        $mp = $this->readyMajorProgram($admin);
        $previewId = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->json('data.previewId');

        $result = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/apply', ['previewId' => $previewId, 'overrides' => [
            ['moodleId' => $this->base + 8, 'termNumber' => 3],
            ['moodleId' => $this->base + 7, 'skip' => true],
        ]])->assertOk()->json('data');

        $byId = collect($result['nodes'])->keyBy('moodleId');
        $this->assertSame('APPLIED', $byId[$this->base + 8]['result']);
        $this->assertSame(3, MoodleSyncCategory::query()->where('moodle_category_id', $this->base + 8)->firstOrFail()->academicUnit->term_number);
        $this->assertSame('SKIPPED', $byId[$this->base + 7]['result']);
    }

    public function test_apply_refuses_a_stale_preview(): void
    {
        $admin = $this->admin();
        $mp = $this->readyMajorProgram($admin);
        $previewId = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->json('data.previewId');

        $this->tree[3]['name'] = 'HND'; // someone renames a category in Moodle after the preview

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/apply', ['previewId' => $previewId])->assertStatus(409);
    }

    public function test_auto_map_needs_the_feature_flag_and_a_structure_profile(): void
    {
        $admin = $this->admin();
        $mp = MajorProgram::query()->create(['code' => 'NOPROF' . $this->tag, 'name' => 'No profile', 'is_active' => true, 'moodle_root_category_id' => $this->base]);

        FeatureFlag::query()->updateOrCreate(['feature' => 'moodle_category_automap'], ['enabled' => false]);
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->assertStatus(403);

        FeatureFlag::query()->updateOrCreate(['feature' => 'moodle_category_automap'], ['enabled' => true]);
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->assertStatus(422);
    }

    public function test_an_invalid_structure_profile_is_rejected(): void
    {
        $admin = $this->admin();
        $mp = MajorProgram::query()->create(['code' => 'BAD' . $this->tag, 'name' => 'Bad profile', 'is_active' => true]);

        $this->actingAs($admin, 'api')->patchJson("/api/v1/academic/major-programs/{$mp->id}", ['structureProfile' => ['levels' => [
            ['depth' => 1, 'typeCode' => 'DEPARTMENT'],
            ['depth' => 2, 'typeCode' => 'FACULTY'], // out of order
        ]]])->assertStatus(422)->assertJsonValidationErrors('structureProfile');
    }

    /** The live Part-Time tree's real naming (2026-10-09): "(PT…)" tags, "&amp;", "ND (NATIONAL DIPLOMA)", and a hidden GNS branch with no programme. */
    public function test_real_part_time_names_and_the_gns_branch_are_classified_and_applied(): void
    {
        $admin = $this->admin();
        $mp = $this->readyMajorProgram($admin); // sets the tag + root; the tree is replaced below
        $p = fn (int ...$offsets) => '/' . implode('/', array_map(fn ($o) => $this->base + $o, $offsets));
        $t = $this->tag;

        $this->tree = [
            $this->cat(0, "Part-Time Programmes {$t}", null, $p(0)),
            $this->cat(21, "(PT) SCHOOL OF TECHNOLOGY {$t}", 0, $p(0, 21)),
            $this->cat(22, "(PT) DEPARTMENT OF COMPUTER SCIENCE {$t}", 21, $p(0, 21, 22)),
            $this->cat(23, '(PT-COM-SCI) ND (NATIONAL DIPLOMA)', 22, $p(0, 21, 22, 23)),
            $this->cat(24, 'ND I', 23, $p(0, 21, 22, 23, 24)),
            $this->cat(25, '(PT-COM-SCI-NDI) 1st Semester', 24, $p(0, 21, 22, 23, 24, 25)),
            $this->cat(26, "SCHOOL OF BUSINESS &amp; MANAGEMENT STUDIES {$t}", 0, $p(0, 26)),
            $this->cat(27, "(PT) 00 GENERAL STUDIES DIVISION (GNS / GST) {$t}", 0, $p(0, 27), visible: 0),
            $this->cat(28, "(PT) ND GNS COURSES {$t}", 27, $p(0, 27, 28), visible: 0),
            $this->cat(29, '(PT) ND I', 28, $p(0, 27, 28, 29), visible: 0),
            $this->cat(30, '(PT) 2nd Semester', 29, $p(0, 27, 28, 29, 30), visible: 0),
        ];
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/pull')->assertCreated();

        $preview = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/preview', ['majorProgramId' => $mp->id])->assertOk()->json('data');
        $nodes = collect($preview['nodes'])->keyBy(fn ($n) => $n['moodleId'] - $this->base);

        $this->assertSame('PROGRAM', $nodes[23]['typeCode'], '"(PT-COM-SCI) ND (NATIONAL DIPLOMA)" is a programme.');
        $this->assertTrue($nodes[23]['willApply']);
        $this->assertSame("ND COMPUTER SCIENCE {$t}", $nodes[23]['entity']['name']);
        $this->assertSame("SCHOOL OF BUSINESS & MANAGEMENT STUDIES {$t}", $nodes[26]['entity']['name'], '"&amp;" is decoded.');
        $this->assertSame('LEVEL', $nodes[29]['typeCode'], '"(PT) ND I" under "ND GNS COURSES" is a level, not a programme.');
        $this->assertSame('ND I', $nodes[29]['levelName']);
        $this->assertTrue($nodes[29]['willApply']);
        $this->assertSame('SEMESTER', $nodes[30]['typeCode']);
        $this->assertSame(2, $nodes[30]['termNumber']);
        $this->assertTrue($nodes[30]['willApply']);

        $result = $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/auto-map/apply', ['previewId' => $preview['previewId']])->assertOk()->json('data');
        $this->assertSame(0, $result['summary']['failed'], json_encode($result['nodes']));

        $unit = fn (int $offset) => MoodleSyncCategory::query()->where('moodle_category_id', $this->base + $offset)->firstOrFail()->academicUnit;
        $gnsDepartment = Department::query()->where('name', "ND GNS COURSES {$t}")->firstOrFail();
        $this->assertSame(Faculty::query()->where('name', "GENERAL STUDIES DIVISION (GNS / GST) {$t}")->value('id'), (int) $gnsDepartment->faculty_id);
        $this->assertSame((int) $unit(28)->id, (int) $unit(29)->parent_id);
        $this->assertSame(Level::query()->where('name', 'ND I')->value('id'), (int) $unit(29)->level_id);
        $this->assertSame(2, $unit(30)->term_number);
        $this->assertSame('NATIONAL_DIPLOMA', Program::query()->where('name', "ND COMPUTER SCIENCE {$t}")->value('program_category'));
    }

    /** Found live 2026-10-09: resolving a root category to its major program left every child under the old placeholder. */
    public function test_resolving_a_category_moves_its_placeholders_children_to_the_linked_unit(): void
    {
        $admin = $this->admin();
        $this->readyMajorProgram($admin); // pulls, then resolves the root to the major program

        $rootUnitId = MoodleSyncCategory::query()->where('moodle_category_id', $this->base)->value('academic_unit_id');
        $schoolUnit = MoodleSyncCategory::query()->where('moodle_category_id', $this->base + 1)->firstOrFail()->academicUnit;

        $this->assertSame((int) $rootUnitId, (int) $schoolUnit->parent_id);
    }

    public function test_structure_profile_name_helpers(): void
    {
        $this->assertSame('ND II', StructureProfile::levelName([0 => 'ND 2', 1 => 'nd', 2 => '2']));
        $this->assertSame('HND I', StructureProfile::levelName([0 => 'HND I', 1 => 'HND', 2 => 'i']));
        $this->assertSame(1, StructureProfile::termNumber('First Semester'));
        $this->assertSame(2, StructureProfile::termNumber('2nd Semester'));
        $this->assertNull(StructureProfile::termNumber('Misc'));
        $this->assertSame(1, StructureProfile::termNumber('(PT-COM-SCI-NDI) 1st Semester'));
        $this->assertSame('General Studies & X (GNS / GST)', StructureProfile::normalizeName('(PT) 00 General  Studies &amp; X (GNS / GST)'));
        $this->assertSame('1st Semester', StructureProfile::normalizeName('1st Semester'), 'A leading ordinal is not an ordering number.');
    }
}
