<?php

namespace Tests\Feature\Course;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseGroup;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\User;
use App\Modules\Course\Services\CourseGroupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2026-11-28: course groups (General Studies, Digital Orientation) come from
 * their own Moodle categories. Their courses get the level and semester of
 * their sub-category, go on every programme's curriculum of the major
 * programme as compulsory, get offerings and are linked to Moodle. A group is
 * never a faculty or department.
 *
 * Moodle's database is TEMPORARY mdl_* tables (see MoodleSetupCheckTest).
 * Moodle categories: 50 ODL Programs > 60 GENERAL STUDIES > 61 GST 100 LEVEL
 * > 62 GST 100 1ST SM / 63 GST 100 2ND SM; 60 > 64 MISC (no level).
 */
class CourseGroupTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Level $l100;

    /** @var list<Program> */
    private array $programs = [];

    private Semester $first;

    private Semester $second;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL (temporary tables).');
        }
        config(['database.connections.moodle' => array_merge(config('database.connections.mysql'), ['prefix' => 'mdl_'])]);
        DB::purge('moodle');
        $s = Schema::connection('moodle');
        $s->create('course_categories', function (Blueprint $t) {
            $t->temporary();
            $t->increments('id');
            $t->string('name');
            $t->integer('parent');
            $t->string('path');
            $t->boolean('visible')->default(true);
        });
        $s->create('course', function (Blueprint $t) {
            $t->temporary();
            $t->increments('id');
            $t->integer('category');
            $t->string('shortname');
            $t->string('fullname');
            $t->text('summary')->nullable();
            $t->boolean('visible')->default(true);
        });
        DB::connection('moodle')->table('course_categories')->insert([
            ['id' => 50, 'name' => 'ODL Programs', 'parent' => 0, 'path' => '/50'],
            ['id' => 60, 'name' => 'GENERAL STUDIES', 'parent' => 50, 'path' => '/50/60'],
            ['id' => 61, 'name' => 'GST 100 LEVEL', 'parent' => 60, 'path' => '/50/60/61'],
            ['id' => 62, 'name' => 'GST 100 1ST SM', 'parent' => 61, 'path' => '/50/60/61/62'],
            ['id' => 63, 'name' => 'GST 100 2ND SM', 'parent' => 61, 'path' => '/50/60/61/63'],
            ['id' => 64, 'name' => 'MISC', 'parent' => 60, 'path' => '/50/60/64'],
        ]);

        $this->u = $u = 'cg'.substr(md5(uniqid('', true)), 0, 6);
        $this->l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(10), 'is_active' => true, 'major_program_id' => $this->mp->id]);
        $this->first = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(4)]);
        $this->second = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'Second', 'start_date' => now()->addMonths(5), 'end_date' => now()->addMonths(10)]);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        foreach (['Eco', 'Soc'] as $p) {
            $this->programs[] = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "$p $u", 'code' => substr("$p$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        }
    }

    private function admin(string $role = 'admin'): User
    {
        $user = User::query()->create(['email' => "{$this->u}$role@test.local", 'username' => "{$this->u}$role", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user->fresh();
    }

    private function moodleCourse(int $id, int $category, string $short): void
    {
        DB::connection('moodle')->table('course')->insert(['id' => $id, 'category' => $category, 'shortname' => $short, 'fullname' => "$short Use of English", 'summary' => '2 CU']);
    }

    private function makeGroup(User $admin): int
    {
        return $this->actingAs($admin, 'api')->postJson('/api/v1/courses/groups', [
            'moodleCategoryId' => 60, 'name' => 'General Studies', 'code' => "GST{$this->u}", 'requiredForDirectEntry' => true, 'majorProgramId' => $this->mp->id,
        ])->assertCreated()->json('data.id');
    }

    public function test_a_group_reads_level_and_semester_from_its_moodle_categories(): void
    {
        $admin = $this->admin();
        $id = $this->makeGroup($admin);

        $data = $this->actingAs($admin, 'api')->getJson('/api/v1/courses/groups')->assertOk()->json('data');
        $group = collect($data['groups'])->firstWhere('id', $id);
        $cats = collect($group['categories'])->keyBy('moodleCategoryId');
        $this->assertSame($this->l100->id, $cats[61]['levelId']);
        $this->assertSame(1, $cats[62]['termNumber']);
        $this->assertSame(2, $cats[63]['termNumber']);
        $this->assertNull($cats[64]['levelId']);
        $this->assertNotContains(60, collect($data['candidates'])->pluck('moodleCategoryId')->all(), 'a group is no longer offered as a candidate');
        $this->assertContains(60, CourseGroupService::categoryIds());
    }

    public function test_sync_puts_the_courses_on_every_programme_with_offerings_linked_to_moodle(): void
    {
        $admin = $this->admin();
        $id = $this->makeGroup($admin);
        $this->moodleCourse(901, 62, 'GST 101');
        $this->moodleCourse(902, 63, 'GST 102');
        $this->moodleCourse(903, 64, 'GST 199');

        $r = $this->actingAs($admin, 'api')->postJson("/api/v1/courses/groups/$id/sync")->assertOk()->json('data');
        $this->assertSame(2, $r['coursesCreated']);
        $this->assertCount(1, $r['problems'], 'the course in a category with no level is reported');

        $gst101 = Course::query()->where('code', 'GST 101')->firstOrFail();
        $this->assertSame([$id, $this->l100->id, 1, 'GENERAL'], [(int) $gst101->course_group_id, (int) $gst101->level_id, (int) $gst101->curriculum_semester, $gst101->course_type]);
        foreach ($this->programs as $p) {
            $pc = ProgramCourse::query()->where('program_id', $p->id)->where('course_id', $gst101->id)->firstOrFail();
            $this->assertTrue((bool) $pc->is_required);
            $this->assertSame($id, (int) $pc->course_group_id);
        }

        $offering = CourseOffering::query()->where('course_id', $gst101->id)->where('semester_id', $this->first->id)->firstOrFail();
        $this->assertSame(901, (int) MoodleSyncCourse::query()->where('course_offering_id', $offering->id)->value('moodle_course_id'));
        $this->assertTrue(CourseOffering::query()->where('course_id', Course::query()->where('code', 'GST 102')->value('id'))->where('semester_id', $this->second->id)->exists());

        // Synced again: nothing new.
        $again = $this->actingAs($admin, 'api')->postJson("/api/v1/courses/groups/$id/sync")->assertOk()->json('data');
        $this->assertSame([0, 0], [$again['coursesCreated'], $again['curriculumAdded']]);
    }

    public function test_a_course_moved_out_of_the_group_leaves_the_curriculum_the_group_added(): void
    {
        $admin = $this->admin();
        $id = $this->makeGroup($admin);
        $this->moodleCourse(911, 62, 'GST 111');
        $this->actingAs($admin, 'api')->postJson("/api/v1/courses/groups/$id/sync")->assertOk();
        $course = Course::query()->where('code', 'GST 111')->firstOrFail();

        DB::connection('moodle')->table('course')->where('id', 911)->update(['category' => 50]);
        $r = $this->actingAs($admin, 'api')->postJson("/api/v1/courses/groups/$id/sync")->assertOk()->json('data');

        $this->assertSame(count($this->programs), $r['curriculumRemoved']);
        $this->assertNull($course->fresh()->course_group_id);
    }

    public function test_an_admin_sets_a_categorys_level_and_semester(): void
    {
        $admin = $this->admin();
        $id = $this->makeGroup($admin);
        $this->actingAs($admin, 'api')->putJson("/api/v1/courses/groups/$id/categories/64", ['levelId' => $this->l100->id, 'termNumber' => 1])->assertOk();
        $this->assertSame([$this->l100->id, 1], [(int) CourseGroup::query()->find($id)->categories()->where('moodle_category_id', 64)->value('level_id'), (int) CourseGroup::query()->find($id)->categories()->where('moodle_category_id', 64)->value('term_number')]);
    }

    public function test_only_admins_manage_groups(): void
    {
        $this->actingAs($this->admin('tutor'), 'api')->getJson('/api/v1/courses/groups')->assertForbidden();
    }
}
