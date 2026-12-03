<?php

namespace Tests\Feature\MoodleSync;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\User;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 2026-10-09 — term categories ("1st Semester", academic_units.term_number)
 * repeat under every program/level, so a course shell must be placed by the
 * course's own program/department + level + term, and a pulled course under
 * a term category must land in that term of the session.
 */
class CoursePlacementTest extends TestCase
{
    use DatabaseTransactions;

    private string $tag;
    private int $moodleBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = strtoupper(substr(md5(uniqid('', true)), 0, 5));
        $this->moodleBase = random_int(600000, 699999) * 10;
    }

    private function type(string $code): int
    {
        return AcademicUnitType::query()->where('code', $code)->value('id');
    }

    private function unit(string $type, ?int $parentId, array $link = []): AcademicUnit
    {
        return AcademicUnit::query()->create(['type_id' => $this->type($type), 'parent_id' => $parentId, 'name' => "$type {$this->tag}", 'is_active' => true] + $link);
    }

    private function mapped(AcademicUnit $unit, int $offset): int
    {
        MoodleSyncCategory::query()->create(['academic_unit_id' => $unit->id, 'moodle_category_id' => $this->moodleBase + $offset, 'moodle_category_name' => $unit->name, 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL']);

        return $this->moodleBase + $offset;
    }

    private function admin(): User
    {
        $u = 'cp' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Place', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    /** @return array{0: Semester, 1: Semester, 2: AcademicSession} first and second semester of a fresh session */
    private function makeSession(): array
    {
        $session = AcademicSession::query()->create(['name' => "S{$this->tag}", 'start_date' => '2031-09-01', 'end_date' => '2032-08-31', 'is_active' => false]);
        // Created out of order on purpose: term order comes from start_date, not id.
        $second = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'Second', 'start_date' => '2032-02-01', 'end_date' => '2032-06-30']);
        $first = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => '2031-09-01', 'end_date' => '2032-01-31']);

        return [$first, $second, $session];
    }

    public function test_a_course_is_pushed_into_its_own_programs_level_and_term_category(): void
    {
        $faculty = Faculty::query()->create(['name' => "Fac {$this->tag}", 'code' => "F{$this->tag}"]);
        $department = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept {$this->tag}", 'code' => "D{$this->tag}"]);
        $nd = Program::query()->create(['department_id' => $department->id, 'name' => "ND {$this->tag}", 'code' => "ND-{$this->tag}", 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 0, 'program_category' => 'NATIONAL_DIPLOMA']);
        $hnd = Program::query()->create(['department_id' => $department->id, 'name' => "HND {$this->tag}", 'code' => "HND-{$this->tag}", 'degree_type' => 'HND', 'duration_years' => 2, 'min_credit_units' => 0, 'program_category' => 'HIGHER_NATIONAL_DIPLOMA']);
        $ndOne = Level::query()->where('name', 'ND I')->firstOrFail();
        $hndOne = Level::query()->where('name', 'HND I')->firstOrFail();

        // Two branches, each with a "1st Semester" (term 1) and "2nd Semester" (term 2) category.
        $deptUnit = $this->unit('DEPARTMENT', null, ['department_id' => $department->id]);
        $ndUnit = $this->unit('PROGRAM', $deptUnit->id, ['program_id' => $nd->id]);
        $ndLevel = $this->unit('LEVEL', $ndUnit->id, ['level_id' => $ndOne->id]);
        $ndTerm1 = $this->mapped($this->unit('SEMESTER', $ndLevel->id, ['term_number' => 1]), 1);
        $ndTerm2 = $this->mapped($this->unit('SEMESTER', $ndLevel->id, ['term_number' => 2]), 2);
        $hndUnit = $this->unit('PROGRAM', $deptUnit->id, ['program_id' => $hnd->id]);
        $hndLevel = $this->unit('LEVEL', $hndUnit->id, ['level_id' => $hndOne->id]);
        $this->mapped($this->unit('SEMESTER', $hndLevel->id, ['term_number' => 2]), 3);

        $course = Course::query()->create(['code' => "C{$this->tag}", 'title' => 'Intro', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $ndOne->id, 'owning_department_id' => $department->id]);
        ProgramCourse::query()->create(['program_id' => $nd->id, 'course_id' => $course->id, 'is_required' => true]);
        [, $second, $session] = $this->makeSession();
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $second->id, 'status' => 'OPEN']);

        $createdIn = null;
        $this->mock(MoodleApiClient::class, function ($m) use (&$createdIn) {
            $m->shouldReceive('getCoursesByField')->andReturn(['courses' => []]);
            $m->shouldReceive('createCourses')->andReturnUsing(function (array $courses) use (&$createdIn) {
                $createdIn = $courses[0]['categoryid'];

                return [['id' => 999]];
            });
            $m->shouldReceive('enrolUsers')->andReturn([]);
        });

        app(MoodleSyncService::class)->pushCourse($offering->id, $this->admin());

        $this->assertSame($ndTerm2, $createdIn, 'Second semester of the session → term 2, under ND / ND I — not the HND branch, not term 1.');
        $this->assertNotSame($ndTerm1, $createdIn);
    }

    public function test_term_number_follows_start_date_order(): void
    {
        [$first, $second] = $this->makeSession();
        $service = app(MoodleSyncService::class);

        $this->assertSame(1, $service->termNumberForSemester($first));
        $this->assertSame(2, $service->termNumberForSemester($second));
        $this->assertSame($second->id, $service->semesterForTerm($first->academic_session_id, 2)?->id);
        $this->assertNull($service->semesterForTerm($first->academic_session_id, 3));
    }

    public function test_resolve_can_create_and_link_a_department_under_the_mapped_parent(): void
    {
        $faculty = Faculty::query()->create(['name' => "Fac {$this->tag}", 'code' => "F{$this->tag}"]);
        $facultyUnit = $this->unit('FACULTY', null, ['faculty_id' => $faculty->id]);
        $this->mapped($facultyUnit, 10);

        $placeholder = $this->unit('UNMAPPED', $facultyUnit->id);
        $mapping = MoodleSyncCategory::query()->create(['academic_unit_id' => $placeholder->id, 'moodle_category_id' => $this->moodleBase + 11, 'moodle_category_name' => 'Dept of Mining', 'parent_moodle_category_id' => $this->moodleBase + 10, 'sync_status' => 'SYNCED', 'sync_direction' => 'PULL', 'needs_mapping' => true]);

        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldReceive('updateCategories')->andReturn([]));

        $this->actingAs($this->admin(), 'api')->postJson("/api/v1/moodle-sync/categories/{$mapping->id}/resolve", [
            'linkedEntity' => ['type' => 'department', 'create' => ['name' => "Mining {$this->tag}"]],
        ])->assertOk()->assertJsonPath('data.needsMapping', false);

        $department = Department::query()->where('name', "Mining {$this->tag}")->firstOrFail();
        $this->assertSame($faculty->id, (int) $department->faculty_id, 'Faculty comes from the mapped Moodle parent.');
        $this->assertNotEmpty($department->code);
        $this->assertSame($department->id, (int) $mapping->fresh()->academicUnit->department_id);
    }
}
